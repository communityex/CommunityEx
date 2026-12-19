<?php
declare(strict_types=1);
require_once __DIR__.'/PhpSafety.php';

// Use the queues themselves as the source of truth. Each item belongs to one
// row. Subscribers receive only fixed labels, local links and aggregate counts.
function adminNoticeQueues(): array {
    global $admin;
    ensure(PHP_SAPI==='cli' || $admin,'Administrator access required.',403);
    static $cached=null;
    // The badge and overview share one snapshot per web request. A long-lived
    // mail worker must always read current counts before preparing a digest.
    if (PHP_SAPI!=='cli' && $cached!==null) return $cached;
    $counts=one(<<<'SQL'
        SELECT
          (SELECT count(*) FROM privacy_cases WHERE status IN ('open','review') AND kind='deletion') AS deletion,
          (SELECT count(*) FROM privacy_cases WHERE status IN ('open','review') AND kind<>'deletion') AS privacy,
          (SELECT count(*) FROM flags WHERE closed=0) AS reports,
          (SELECT count(*) FROM posts WHERE hidden=2) AS heldposts,
          (SELECT count(*) FROM downloads WHERE hidden=2 AND paid=0) AS heldfiles,
          (SELECT count(*) FROM moderation_cases WHERE state='open') AS moderation,
          (SELECT count(*) FROM registration_requests WHERE method='review' AND expires>?) AS applications,
          (SELECT count(*) FROM gallery_images WHERE state='pending') AS gallery,
          (SELECT count(*) FROM shop_orders WHERE state='submitted') AS orders,
          (SELECT count(*) FROM shop_orders WHERE state='confirmed') AS confirmed,
          (SELECT count(*) FROM blog_entries WHERE state='pending') +
            (SELECT count(*) FROM blog_comments c JOIN blog_entries e ON e.id=c.entry
             WHERE c.state='pending' AND e.state='published') AS blogs,
          (SELECT count(*) FROM feedback WHERE state='pending') AS feedback,
          (SELECT count(*) FROM status_updates WHERE state='pending') AS updates,
          (SELECT count(*) FROM status_replies WHERE state='pending') AS replies,
          (SELECT count(*) FROM club_members WHERE state='pending') AS clubs
        SQL,[time()]);
    $destinations=[
        'deletion'=>['Deletion requests','privacy-admin&filter=deletion'],
        'privacy'=>['Other privacy requests','privacy-admin&filter=other'],
        'reports'=>['Open reports','reports'],
        'moderation'=>['Open moderation cases','moderation&filter=open'],
        'applications'=>['Membership applications','guard'],
        'gallery'=>['Photos awaiting review','gallery-review&filter=pending'],
        'orders'=>['New orders','commerce-orders&filter=submitted'],
        'confirmed'=>['Confirmed orders to monitor','commerce-orders&filter=confirmed'],
        'blogs'=>['Blog entries and comments','blog-review&filter=pending'],
        'feedback'=>['Comments and reviews','feedback-review&filter=pending'],
        'updates'=>['Member updates','status-review&from=update&filter=pending'],
        'replies'=>['Replies to member updates','status-review&from=reply&filter=pending'],
        'clubs'=>['Club applications','clubs']
    ];
    $rows=[];
    foreach ($destinations as $key=>[$label,$route]) {
        $rows[$key]=['label'=>$label,'url'=>'?p='.$route,'count'=>(int)$counts[$key]];
    }
    if ($counts['heldposts']) $rows['heldposts']=['label'=>'Posts awaiting approval','url'=>'?p=approvals#pending-posts','count'=>(int)$counts['heldposts']];
    if ($counts['heldfiles']) $rows['heldfiles']=['label'=>'Downloads awaiting approval','url'=>'?p=approvals#pending-downloads','count'=>(int)$counts['heldfiles']];
    if (PHP_SAPI!=='cli') $cached=$rows;
    return $rows;
}

function adminNoticeBadge(): string {
    global $admin;
    if (!$admin) return '';
    $count=array_sum(array_column(adminNoticeQueues(),'count'));
    // This is a web-process observation, independent of the queues used by mail.
    $php=PhpSafety::badge();
    if (!$count) return $php;
    $text=cxHtml('Administrator review queue ({count} open)',['count'=>number_format($count)]);
    return '<a class="badge" href="?p=admin#admin-notices" aria-label="'.$text.'" title="'.$text.'">'.
        ($count>99?'99+':$count).'</a>'.$php;
}

function adminNoticePanel(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    $rows=adminNoticeQueues();
    $total=array_sum(array_column($rows,'count'));
    echo '<section class="card pad" id="admin-notices" tabindex="-1"><h2>'.cxHtml('Review queue').' <span class="badge">'.
        number_format($total).'</span></h2>';
    if (!$total) echo '<p class="muted">'.cxHtml('No outstanding items.').'</p>';
    else {
        echo '<p class="muted">'.cxHtml('Open a queue to review the items. Counts update as staff resolve them.').'</p>';
        foreach ($rows as $row) {
            if (!$row['count']) continue;
            echo '<a class="row stat" href="'.esc($row['url']).'"><span class="grow">'.cxHtml($row['label']).
                '</span><span class="badge">'.number_format($row['count']).'</span></a>';
        }
    }
    echo '</section>';
}
