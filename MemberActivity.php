<?php
declare(strict_types=1);

/**
 * Each branch returns just an ID, a kind and a sort key. Apply the reader's
 * permissions before counting or paging, and fetch text only for the page.
 * Personal actions (likes, follows, downloads, reads and messages) stay out.
 */
function memberTimeline(int $uid,bool $forumOnly=false): array {
    global $me,$boards;
    $scope=implode(',',array_map('intval',array_keys($boards)))?:'0';
    // The thread index starts with (topic, hidden). A prior visible post
    // settles most rows immediately. Only the first visible post needs a
    // second check so hiding the opener never promotes a reply to a topic.
    $entries=["SELECT CASE
        WHEN EXISTS(SELECT 1 FROM posts earlier WHERE earlier.topic=p.topic AND earlier.hidden=0
            AND (earlier.created,earlier.id)<(p.created,p.id)) THEN 'reply'
        WHEN EXISTS(SELECT 1 FROM posts earlier WHERE earlier.topic=p.topic AND earlier.hidden<>0
            AND (earlier.created,earlier.id)<(p.created,p.id)) THEN 'reply'
        ELSE 'topic' END AS kind,
        p.id AS item,p.created AS stamp FROM posts p JOIN topics t ON t.id=p.topic
        WHERE p.author=? AND p.hidden=0 AND t.hidden=0 AND t.archived=0 AND t.board IN ($scope)"];
    if (!$forumOnly) {
        if (blogDirectoryVisible()) {
            $entries[]="SELECT 'blog',e.id,COALESCE(e.published,e.created)
                FROM blog_entries e JOIN blog_categories c ON c.id=e.category
                WHERE e.author=? AND e.state='published' AND ".blogScope();
        }
        $entries[]="SELECT 'photo',i.id,i.created FROM gallery_images i JOIN gallery_albums a ON a.id=i.album
            WHERE i.author=? AND i.state='published' AND a.archived=0 AND ".galleryAlbumScope();
        if (statusDirectoryVisible()) {
            $entries[]="SELECT 'status',s.id,s.created ".statusFrom()." AND s.author=? AND s.state='published'";
        }
        $cats=implode(',',array_map('intval',array_keys(collectionsFor($me))))?:'0';
        $entries[]="SELECT 'download',d.id,d.created FROM downloads d
            WHERE d.author=? AND d.collection IN ($cats) AND d.hidden=0 AND d.paid=0";
    }
    $sql='('.implode(' UNION ALL ',$entries).') activity_rows';
    $args=array_fill(0,count($entries),$uid);
    $totals=['all'=>0,'topics'=>0,'replies'=>0,'other'=>0];
    foreach (rows("SELECT kind,COUNT(*) total FROM $sql GROUP BY kind",$args) as $r) {
        $key=match($r['kind']){'topic'=>'topics','reply'=>'replies',default=>'other'};
        $totals[$key]+=(int)$r['total'];
        $totals['all']+=(int)$r['total'];
    }
    if ($forumOnly) unset($totals['other']);
    $filter=param('filter','all');
    if (!isset($totals[$filter])) $filter='all';
    $where=match($filter) {
        'topics'=>" WHERE kind='topic'",'replies'=>" WHERE kind='reply'",
        'other'=>" WHERE kind NOT IN ('topic','reply')",default=>''
    };
    $pages=pageCount($totals[$filter]);
    global $offset;
    $list=$totals[$filter]?rows("SELECT * FROM $sql$where ORDER BY stamp DESC,kind,item DESC LIMIT ".PAGE." OFFSET $offset",$args):[];
    $ids=[];
    foreach ($list as $r) $ids[$r['kind']][]=(int)$r['item'];
    $detail=[];
    // Repeat access conditions on text reads in case an item changed while
    // the list was being assembled. No post or image blob is fetched in full.
    foreach ($ids as $kind=>$keys) {
        $subset=implode(',',$keys);
        $query=match($kind) {
            'topic','reply'=>"SELECT p.id,t.title,b.name section_name,substr(p.body,1,900) sample_text
                FROM posts p JOIN topics t ON t.id=p.topic JOIN boards b ON b.id=t.board
                WHERE p.id IN ($subset) AND p.author=? AND p.hidden=0 AND t.hidden=0 AND t.archived=0 AND t.board IN ($scope)",
            'blog'=>"SELECT e.id,e.title,c.name section_name,substr(e.body,1,900) sample_text FROM blog_entries e
                JOIN blog_categories c ON c.id=e.category WHERE e.id IN ($subset) AND e.author=? AND e.state='published' AND ".blogScope(),
            'photo'=>"SELECT i.id,a.title,i.caption sample_text FROM gallery_images i JOIN gallery_albums a ON a.id=i.album
                WHERE i.id IN ($subset) AND i.author=? AND i.state='published' AND a.archived=0 AND ".galleryAlbumScope(),
            'download'=>"SELECT d.id,d.title,c.name section_name,substr(d.description,1,900) sample_text FROM downloads d
                JOIN collections c ON c.id=d.collection WHERE d.id IN ($subset) AND d.author=? AND d.hidden=0 AND d.paid=0 AND d.collection IN ($cats)",
            'status'=>"SELECT s.id,owner.name title,s.body sample_text ".statusFrom()." AND s.id IN ($subset) AND s.author=? AND s.state='published'"
        };
        $detail[$kind]=array_column(rows($query,[$uid]),null,'id');
    }
    $cards=[];
    foreach ($list as $r) {
        $item=$detail[$r['kind']][$r['item']]??null;
        if ($item) $cards[]=$r+$item;
    }
    return compact('totals','filter','pages','cards');
}

function memberDate(int $timestamp,bool $exact=false): string {
    if ($timestamp<=0 || $timestamp>time()) return cxHtml('Not recorded');
    $date=static fn(string $format)=>function_exists('siteDate')?siteDate($format,$timestamp):
        UiLanguage::date(new DateTimeImmutable('@'.$timestamp),$format);
    // Never put a private sign-in time into a tooltip or machine-readable attribute.
    $iso=$date($exact?'c':'Y-m-d');
    $format='M j, Y';
    return '<time datetime="'.esc($iso).'">'.esc($date($format.($exact?' · H:i:s T':''))).'</time>';
}

function memberFacts(array $user,bool $exact,bool $showLogin,bool $email=false): void {
    echo '<dl class="member-facts"><div><dt>'.cxHtml('Joined').'</dt><dd>'.memberDate((int)$user['joined']).'</dd></div>';
    if ($showLogin) {
        $login=(int)$user['last_login'];
        if ($login>0 && $login<=time()) echo '<div><dt>'.cxHtml('Last login').'</dt><dd>'.memberDate($login,$exact).'</dd></div>';
        elseif (!empty($user['seen'])) echo '<div><dt>'.cxHtml('Last activity').'</dt><dd>'.memberDate((int)$user['seen'],$exact).'</dd></div>';
        else echo '<div><dt>'.cxHtml('Last login').'</dt><dd>'.cxHtml('Not recorded').'</dd></div>';
    }
    if ($email) echo memberEmail($user);
    echo '</dl>';
}

function memberEmail(array $user): string {
    return '<div class="member-email"><dt>'.icon('lock',14).cxHtml('Email address').'</dt><dd>'.
        (trim((string)$user['email'])!==''?esc($user['email']):cxHtml('Not recorded')).'</dd></div>';
}

function memberFeed(int $uid,array $feed): void {
    $labels=['all'=>'All activity','topics'=>'Topics','replies'=>'Replies','other'=>'Other activity'];
    $types=['topic'=>['Topic','chat','jump'],'reply'=>['Reply','next','jump'],'blog'=>['Blog entry','book','blog'],
        'status'=>['Status update','activity','status'],'photo'=>['Photo','layers','photo'],'download'=>['Download','file','downloads']];
    echo '<section class="card member-feed" id="activity"><header class="pad"><h2>'.cxHtml('Recent activity').'</h2>';
    echo '<nav class="member-tabs" aria-label="'.cxHtml('Recent activity').'">';
    foreach ($feed['totals'] as $key=>$n) {
        $current=$key===$feed['filter']?' aria-current="page"':'';
        echo '<a'.$current.' href="?p=member&amp;id='.$uid.'&amp;filter='.$key.'#activity">'.cxHtml($labels[$key]).
            ' <span>'.number_format($n).'</span></a>';
    }
    echo '</nav></header>';
    if (!$feed['cards']) echo '<p class="empty">'.cxHtml('No visible activity yet.').'</p>';
    foreach ($feed['cards'] as $r) {
        [$type,$icon,$route]=$types[$r['kind']];
        $body=(string)$r['sample_text'];
        $text=function_exists('seoSummary')?seoSummary($body):mb_strimwidth(trim(strip_tags($body)),0,155,'…');
        echo '<article class="member-entry"><span class="member-glyph">'.icon($icon).'</span><div>'.
            '<div class="member-context"><strong>'.cxHtml($type).'</strong>';
        if (!empty($r['section_name'])) echo '<span>'.esc($r['section_name']).'</span>';
        echo ago((int)$r['stamp']).'</div><h3><a href="?p='.$route.'&amp;id='.(int)$r['item'].'">'.esc($r['title']).'</a></h3>';
        if ($text!=='') echo '<p dir="auto">'.esc($text).'</p>';
        echo '</div></article>';
    }
    pagination($feed['pages']);
    echo '</section>';
}
