<?php
declare(strict_types=1);

require_once __DIR__.'/AdminMembers.php';
require_once __DIR__.'/AdminDownloads.php';

const ADMIN_NAV=[
    'Community'=>['admin'=>'Overview','admin-members'=>'Members','group-access'=>'Group access','group-limits'=>'Group limits','admin-forums'=>'Forums','admin-downloads'=>'Downloads',
        'gallery-review'=>'Gallery review','post-images'=>'Post images','reports'=>'Reports'],
    'Publishing'=>['appearance'=>'Themes','blocks'=>'Blocks','pages'=>'Pages','menus'=>'Menus','events'=>'Events','gallery'=>'Albums',
        'clubs'=>'Clubs','blog-settings'=>'Blogs','blog-review'=>'Review entries','courses'=>'Courses'],
    'Moderation'=>['moderation'=>'Case history','polls'=>'Polls','status-review'=>'Member updates','feedback-review'=>'Comments & ratings','achievement-admin'=>'Achievements'],
    'Commerce'=>['commerce-admin'=>'Store settings','commerce-products'=>'Products','commerce-orders'=>'Orders'],
    'Configuration'=>['general'=>'General settings','security-review'=>'Security review','privacy-admin'=>'Privacy & requests','guard'=>'Registration & spam','email'=>'Email settings',
        'site-controls'=>'IP blocks & embeds','storage'=>'File storage','imports'=>'Import forums','rss-import'=>'Import RSS','migration'=>'Migration review','admin-audit'=>'Activity log']
];

function adminSection(string $route): bool {
    if (in_array($route,['page-editor','event-edit','club-edit','club-members','course-admin','blog-editor'],true)) return true;
    if ($route==='gallery') return param('filter')==='albums';
    foreach (ADMIN_NAV as $items) if (isset($items[$route])) return true;
    return false;
}

function adminNav(string $route): void {
    $current=['event-edit'=>'events','page-editor'=>'pages','club-edit'=>'clubs','club-members'=>'clubs','course-admin'=>'courses','blog-editor'=>'blog-settings'][$route]??$route;
    echo '<div class="admin-shell"><aside class="card admin-rail"><a class="admin-head" href="?p=admin">'.icon('tool').' Administration</a>';
    // A compact native disclosure keeps the mobile controls keyboard accessible.
    echo '<details><summary>Manage community</summary></details><nav aria-label="Administration">';
    foreach (ADMIN_NAV as $label=>$items) {
        echo '<div><h2>'.esc($label).'</h2>';
        foreach ($items as $key=>$name) {
            $attr=$key===$current?' aria-current="page"':'';
            $extra=match($key){'gallery'=>'&amp;filter=albums','events'=>'&amp;filter=all',default=>''};
            echo '<a href="?p='.$key.$extra.'"'.$attr.'>'.esc($name).'</a>';
        }
        echo '</div>';
    }
    echo '</nav></aside><div class="admin-main">';
}

function adminPage(int $id): void {
    global $admin,$boards;
    ensure($admin,'Administrator access required.',403);
    if ($id) {adminForums($id);return;}
    titleBar('Administration','<a class="btn soft" href="?p=appearance">Customize theme</a><a class="btn primary" href="?p=admin-forums&amp;edit=add">Add forum</a>');
    echo '<div class="admin-counts">';
    foreach ([
        'admin-members'=>['Members',value('SELECT count(*) FROM users')],
        'admin-forums'=>['Forums',count($boards)],
        'admin-downloads'=>['Downloads',value('SELECT count(*) FROM downloads')],
        'gallery'=>['Albums',value('SELECT count(*) FROM gallery_albums')]
    ] as $route=>[$label,$count]) {
        $extra=$route==='gallery'?'&amp;filter=albums':'';
        echo '<a class="card" href="?p='.$route.$extra.'"><strong>'.number_format($count).'</strong><span>'.$label.' <span aria-hidden="true">↗</span></span></a>';
    }
    echo '</div><div class="admin-dash"><div class="stack"><section class="card pad"><h2>Review queue</h2>';
    foreach ([
        'reports'=>['Open reports',value('SELECT count(*) FROM flags WHERE closed=0')],
        'guard'=>['Membership applications',value("SELECT count(*) FROM registration_requests WHERE method='review' AND expires>?",[time()])],
        'gallery-review'=>['Photos awaiting review',value("SELECT count(*) FROM gallery_images WHERE state='pending'")]
    ] as $route=>[$label,$count]) {
        echo '<a class="row stat" href="?p='.$route.'"><span class="grow">'.$label.'</span><span class="badge">'.number_format($count).'</span></a>';
    }
    echo '</section><section class="card pad"><h2>Community settings</h2>'.form('settings').
        input('title','Site name',setting('title'),'text',60).input('intro','Welcome text',setting('intro'),'text',200,false).
        box('open','Allow new accounts',setting('registration')==='open').
        '<a href="?p=guard">Registration, spam filters &amp; account approvals</a><button class="primary">Save settings</button></form></section></div>';
    echo '<div class="stack"><section class="card pad"><h2>Site status</h2><p>CommunityEx '.VERSION.' · '.(maintenanceActive()?'Maintenance mode':'Online').'</p>';
    echo '<p>'.number_format(value('SELECT count(*) FROM topics')).' topics · '.number_format(value('SELECT count(*) FROM posts')).' posts</p>';
    echo '<p>'.count(accessible(null)).' of '.count($boards).' forums and categories visible to guests.</p>';
    echo '<a class="more" href="?p=general">General settings</a></section><section class="card pad"><h2>Recent changes</h2>';
    adminHistory(5,0);
    echo '<a class="more" href="?p=admin-audit">Full activity log →</a></section></div></div>';
}

function adminHistory(int $count,int $start): void {
    $events=rows("SELECT a.event,a.created,u.name FROM audit a LEFT JOIN users u ON u.id=a.actor ORDER BY a.id DESC LIMIT $count OFFSET $start");
    if (!$events) echo '<p class="muted">No changes recorded.</p>';
    foreach ($events as $a) echo '<div class="admin-event">'.esc($a['event']).'<br><small>'.esc($a['name']??'System').' · '.
        esc(siteDate('j M Y, H:i',$a['created'])).'</small></div>';
}

function adminLog(): void {
    global $admin,$offset;
    ensure($admin,'Administrator access required.',403);
    titleBar('Activity log');
    echo '<section class="card pad">';
    adminHistory(PAGE,$offset);
    echo '</section>';
    pagination((int)ceil(value('SELECT count(*) FROM audit')/PAGE));
}

function adminForums(int $id): void {
    global $admin,$boards;
    ensure($admin,'Administrator access required.',403);
    if ($id || param('edit')==='add') {
        titleBar($id?'Forum settings':'New forum','<a class="btn soft" href="?p=admin-forums">All forums</a>');
        boardEditor($id);
        return;
    }
    titleBar('Forums','<a class="btn primary" href="?p=admin-forums&amp;edit=add">'.icon('plus',16).'Add forum</a>');
    $q=param('q');
    $access=param('filter');
    $visible=accessible(null);
    $counts=array_column(rows('SELECT board,count(*) AS n FROM topics GROUP BY board'),'n','board');
    echo '<section class="card pad"><form method="get" class="row"><input type="hidden" name="p" value="admin-forums">'.
        '<input class="grow" aria-label="Find forum" name="q" value="'.esc($q).'" placeholder="Find forum" maxlength="120">'.
        '<select name="filter" aria-label="Guest access">'.options([''=>'All forums','public'=>'Guest visible','restricted'=>'Restricted'],$access).
        '</select><button class="soft">Filter</button></form><p class="muted">Guest access includes restrictions inherited from parent forums.</p>';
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
        $read=$board['readonly']?' · Staff posting':'';
        $label=match($board['access']){'public'=>$guest?'Public':'Restricted by parent','groups'=>'Selected groups','members'=>'Members',default=>'Admin only'};
        $meta=in_array($board['kind'],['category','redirect'],true)?ucfirst($board['kind']):number_format($counts[$key]??0).' topics';
        echo '<div class="row admin-forum">'.icon($board['icon']).'<div class="grow"><small>'.$parent.'</small><b>'.esc($board['name']).
            '</b><br><small>'.$meta.$read.' · Position '.(int)$board['position'].'</small></div><span class="badge">'.$label.'</span>'.
            '<a class="btn soft" aria-label="Edit '.esc($board['name']).'" href="?p=admin-forums&amp;id='.$key.'">Edit</a></div>';
    }
    if (!$found) echo '<p>No matching forums.</p>';
    echo '</section>';
}
