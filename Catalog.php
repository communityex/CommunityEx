<?php
declare(strict_types=1);
require_once __DIR__.'/MemberPackages.php';
require_once __DIR__.'/ExternalPackages.php';

// Callers supply IDs from an already-authorized page. The download and preview
// endpoints still recheck the requesting viewer's access to each file.
function attachmentGroups(string $kind,array $ids): array {
    global $staff;
    ensure(in_array($kind,['post','message','download','avatar'],true),'Unknown file context.');
    if (!$ids) return [];
    $hidden=$kind==='post' && !$staff?' AND COALESCE(pm.hidden,0)=0':'';
    $slots=implode(',',array_fill(0,count($ids),'?'));
    $groups=[];
    foreach (rows("SELECT f.$kind AS owner_id,f.id,f.name,f.post,f.bytes,f.digest,m.state,m.root,m.relative_path,m.expected,m.sha256,s.actual,nf.store AS native_store,
        COALESCE(pm.hidden,0) AS image_hidden,COALESCE(pm.revision,0) AS image_revision
        FROM files f LEFT JOIN media m ON m.file=f.id LEFT JOIN media_sizes s ON s.file=f.id
        LEFT JOIN native_files nf ON nf.file=f.id LEFT JOIN post_image_moderation pm ON pm.file=f.id WHERE f.$kind IN ($slots) $hidden ORDER BY f.id",$ids) as $file) {
        $groups[$file['owner_id']][]=$file;
    }
    return $groups;
}
function attachmentDisplaySize(array $file): ?int {
    return $file['digest']?$file['bytes']:($file['root']===null?nativeFileSize($file):linkedSize($file));
}

// A public listing can have private packages. Do not expose a filename, file
// ID or storage path here, or suggest signing up for a screenshot-only listing.
function downloadAccessNotice(int $id,array $files): void {
    global $me;
    foreach ($files as $file) {
        if ($file['image_hidden'] || !in_array($file['root'],['downloads',null],true)
            || attachmentDisplaySize($file)===null) continue;
        if (!sourcePackageGroups((int)value('SELECT collection FROM downloads WHERE id=?',[$id]))) return;
        echo '<div class="download-access notice">';
        if ($me) echo cxHtml('Downloads are restricted to eligible members.');
        else {
            $next='&amp;next=download&amp;id='.$id;
            echo '<span>'.cxHtml('Sign in to check your download access.').'</span>'.
                '<a class="btn primary" href="?p=login'.$next.'">'.cxHtml('Sign in').'</a>';
            if (!Assurance::restricted() && !maintenanceActive() && setting('registration')==='open')
                echo '<a class="btn soft" href="?p=register'.$next.'">'.cxHtml('Create an account').'</a>';
        }
        echo '</div>';
        return;
    }
}
function attachments(string $kind,int $id): void {
    global $admin;
    $files=attachmentGroups($kind,[$id])[$id]??[];
    if ($kind==='download' && !$admin && listingOnly($id)) {
        downloadAccessNotice($id,$files);
        foreach ($files as $file) {
            if ($file['root']!=='screenshots' || !postImageType($file['name'])) continue;
            $size=linkedSize($file);
            if (!$size || $size>GALLERY_IMPORT_LIMIT) continue;
            $url='?p=preview&amp;id='.$file['id'];
            echo '<a class="thumbnail" href="'.$url.'"><img loading="lazy" alt="" src="'.$url.'"></a>';
        }
        return;
    }
    renderAttachmentList($kind,$files);
}
function renderAttachmentList(string $kind,array $files): void {
    global $staff;
    if (!$files) return;
    echo '<div class="filelist">';
    foreach ($files as $f) {
        $image=$kind==='post' && postImageType($f['name']);
        $protected=ProtectedStorage::keyed($f['native_store']??null);
        if ($f['image_hidden']) {
            if ($staff) echo '<a class="btn soft" href="?p=post-images&amp;id='.$f['id'].'">'.cxHtml('Review hidden image').'</a>';
            continue;
        }
        $size=attachmentDisplaySize($f);
        $ok=$size!==null;
        $size??=0;
        $unit=match(true){$size>=1073741824=>3,$size>=1048576=>2,$size>=1024=>1,default=>0};
        $label=number_format($size/(1024**$unit),$unit?1:0).' '.['B','KiB','MiB','GiB'][$unit];
        if ($ok && $size<=GALLERY_IMPORT_LIMIT && $f['root']!=='downloads' && postImageType($f['name']) && (!$image || galleryGdReady())) {
            $url='?p=preview&amp;id='.$f['id'].($protected?ProtectedStorage::link($f['id'],'preview'):'');
            echo '<a class="thumbnail" href="'.$url.'" target="_blank" rel="noopener"><img loading="lazy" decoding="async" alt="'.esc($f['name']).'" src="'.$url.($image?'&amp;size=thumb':'').'"></a>';
        }
        $body=icon('file',16).'<span>'.esc($f['name']).'</span><small>'.($ok?$label:cxHtml('Unavailable')).'</small>';
        if ($ok && $f['root']==='downloads') echo '<a class="btn primary" href="?p=file&amp;id='.$f['id'].'">'.cxHtml('Download').' '.$body.'</a>';
        elseif ($ok) echo '<a class="btn soft" href="?p=file&amp;id='.$f['id'].($protected?ProtectedStorage::link($f['id'],'file'):'').'">'.$body.'</a>';
        else echo '<span class="btn unavailable">'.$body.'</span>';
        if ($image && $staff) echo postImageControl($f,'post');
    }
    echo '</div>';
}
// Only enrich rows already selected for the current reader. The listing and
// sidebar keep the file and author as independent keyboard targets.
function downloadBylines(array $items): array {
    if (!$items) return [];
    $ids=implode(',',array_map('intval',array_column($items,'id')));
    $out=[];
    foreach (rows("SELECT d.id,d.author,u.name username FROM downloads d JOIN users u ON u.id=d.author
        WHERE d.id IN ($ids) AND u.blocked=0") as $row) {
        if (trim($row['username'])==='') continue;
        $label=personLink($row);
        $out[$row['id']]='<span class="download-byline">'.cxHtml('By').' '.$label.'</span>';
    }
    return $out;
}

function downloadTotals(array $item): string {
    $views=(int)$item['views'];
    $hits=(int)$item['hits'];
    return '<span class="download-counts">'.number_format($views).' '.cxHtml($views===1?'view':'views').
        ' · '.number_format($hits).' '.cxHtml($hits===1?'download':'downloads').'</span>';
}

// Sparse flags work on existing catalogues without rewriting imported rows.
// The outer query (alias d) always applies category and visibility checks.
function downloadFlagSql(string $flag): string {
    global $db;
    $prefix=match($flag) {'pin'=>'download_pin_','feature'=>'download_feature_'};
    $key=isMysql($db)?"CONCAT('$prefix',d.id)":"('$prefix' || CAST(d.id AS TEXT))";
    return "(SELECT COUNT(*) FROM settings df WHERE df.name=$key AND df.value='1')";
}
function downloadBadges(array $row): string {
    return ($row['pinned']?' <span class="badge">'.cxHtml('Pinned').'</span>':'').
        ($row['featured']?' <span class="badge">'.cxHtml('Featured').'</span>':'');
}

// Resolve the trail through the same category and listing checks as the page.
// Never show the title of an inaccessible listing in a breadcrumb or error.
function downloadTrail(int $id): string {
    global $me,$admin;
    $all=collectionsFor($me);
    $path=icon('next',14).'<a href="?p=downloads">'.cxHtml('Downloads').'</a>';
    $file=null;
    if ($id) {
        $file=one('SELECT collection,title,hidden,paid FROM downloads WHERE id=?',[$id]);
        if (!$file || $file['hidden']===4 || (!$admin && ($file['hidden'] || $file['paid']))) return $path;
    }
    $parent=(int)($file['collection']??param('category','0'));
    $categories=[];
    while ($parent) {
        if (!isset($all[$parent]) || isset($categories[$parent])) return $path;
        $categories[$parent]=$all[$parent]['name'];
        $parent=(int)$all[$parent]['parent'];
    }
    foreach (array_reverse($categories,true) as $key=>$name) {
        $path.=icon('next',14).'<a class="trail-category" href="?p=downloads&amp;category='.$key.'">'.esc($name).'</a>';
    }
    if ($file) $path.=icon('next',14).'<span class="trail-file" aria-current="page">'.esc($file['title']).'</span>';
    return $path;
}

// A forum administrator may read receipts on an accessible file. This
// does not elevate the viewer's role for hidden files or management tools.
function canReadDownloadHistory(): bool {
    global $admin,$me;
    return $admin || ($me && class_exists(AdminSession::class,false) && AdminSession::eligible());
}

function fileSummary(array $item): void {
    $views=(int)$item['views'];
    $hits=(int)$item['hits'];
    echo '<aside class="file-summary card pad"><h2>'.icon('file',20).cxHtml('File information').'</h2>'.
        '<dl class="download-counts"><div><dt>'.cxHtml('Views').'</dt><dd>'.number_format($views).'</dd></div>'.
        '<div><dt>'.cxHtml('Downloads').'</dt><dd>'.number_format($hits).'</dd></div></dl>';
    echo '<dl class="file-details">';
    if ($item['version']) echo '<div><dt>'.cxHtml('Version').'</dt><dd>'.esc($item['version']).'</dd></div>';
    echo '<div><dt>'.cxHtml('Updated').'</dt><dd>'.ago((int)$item['updated']).'</dd></div></dl>';
    if (canReadDownloadHistory()) fileReaders((int)$item['id']);
    echo '</aside>';
}

function fileReaders(int $id): void {
    global $admin,$me;
    ensure(canReadDownloadHistory(),'Administrator access required.',403);
    if (!$admin) {
        $collection=value('SELECT collection FROM downloads WHERE id=? AND hidden=0 AND paid=0',[$id]);
        ensure($collection && isset(collectionsFor($me)[$collection]),'Download not found.',404);
    }
    $page=min(100000,max(1,(int)param('readers','1')));
    $start=($page-1)*10;
    $all=setting('download_reader_history')==='all';
    $since=$all?0:time()-30*86400;
    $list=rows('SELECT u.id,u.name,MAX(r.recorded) latest,COUNT(*) total,SUM(r.handoff) redirects
        FROM download_receipts r JOIN users u ON u.id=r.reader_id
        WHERE r.listing=? AND r.recorded>=? GROUP BY u.id,u.name
        ORDER BY latest DESC,u.id LIMIT 11 OFFSET '.$start,[$id,$since]);
    // Never label all unlinked activity as guests. Deleted accounts and old
    // backups without member IDs also contribute to the daily totals.
    $logged=(int)value('SELECT SUM(hits) FROM download_daily WHERE download=?',[$id]);
    $linked=(int)value('SELECT COUNT(*) FROM download_receipts WHERE listing=? AND recorded>=?',[$id,$since]);
    echo '<details class="file-readers" id="readers" open><summary>'.icon('lock',15).
        cxHtml('Download history').'</summary><small>'.($all?'All recorded activity':'Member names for the last 30 days').'</small>';
    echo '<div><b>'.number_format($linked).' linked to members</b>'.
        '<small>'.number_format(max(0,$logged-$linked)).' guest or unlinked downloads · All time</small></div>';
    if (!$list) echo '<p class="muted">No recorded members on this page.</p>';
    foreach (array_slice($list,0,10) as $row) {
        $external=(int)$row['redirects'];
        $local=(int)$row['total']-$external;
        echo '<div><b>'.profileName((int)$row['id'],$row['name']).'</b>'.
            '<small>'.number_format($local).' '.cxHtml($local===1?'download':'downloads').
            ($external?' · '.number_format($external).' external redirects':'').' · '.ago((int)$row['latest']).'</small></div>';
    }
    $href='?p=downloads&amp;id='.$id.'&amp;readers=';
    if ($page>1) echo '<a class="more" href="'.$href.($page-1).'#readers">'.cxHtml('Previous').'</a> ';
    if (count($list)>10) echo '<a class="more" href="'.$href.($page+1).'#readers">'.cxHtml('Next').'</a>';
    echo '</details>';
}

// Only search fields displayed on a download listing. File metadata, external
// package URLs and private paths are never part of a search match.
function downloadSearchClause(string $phrase,array &$params): string {
    array_push($params,$phrase,$phrase,$phrase);
    return '(instr(lower(title),lower(?)) OR instr(lower(version),lower(?)) OR instr(lower(description),lower(?)))';
}

function catalogPage(int $id): void {
    global $me,$admin,$offset,$boards;
    $collections=collectionsFor($me);
    $scope=implode(',',array_map('intval',array_keys($collections)))?:'0';
    $cat=(int)param('category','0');
    $pin=downloadFlagSql('pin');
    $feature=downloadFlagSql('feature');
    if ($id) {
        $d=one("SELECT d.*,$pin pinned,$feature featured,f.seen,COALESCE(c.revision,0) revision,c.version_edit,c.package_edit,c.details_edit
            FROM downloads d
            LEFT JOIN download_follows f ON f.download=d.id AND f.user=?
            LEFT JOIN download_changes c ON c.download=d.id
            WHERE d.id=? AND collection IN ($scope)",[$me['id']??null,$id]);
        ensure($d && $d['hidden']!==4 && ($admin || (!$d['hidden'] && !$d['paid'])),'Download not found.',404);
        // Count a visible listing page, independently of package transfers.
        // Feedback paging, category searches, HEAD and staff previews do not count.
        if (!$d['hidden'] && !$d['paid'] && ($_SERVER['REQUEST_METHOD']??'')==='GET'
            && !isset($_GET['filter']) && !isset($_GET['readers']) && (int)($GLOBALS['page']??1)===1) {
            $changed=query('UPDATE downloads SET views=views+1 WHERE id=? AND hidden=0 AND paid=0 AND views<9223372036854775807',[$id]);
            if ($changed->rowCount()) $d['views']++;
        }
        $tools='<a class="btn soft" href="?p=downloads&amp;category='.$d['collection'].'">'.cxHtml('Back to category').'</a>';
        if ($admin) $tools.='<a class="btn soft" href="?p=admin-downloads&amp;id='.$id.'">'.cxHtml('Manage listing').'</a>';
        if ($me && !$d['hidden'] && !$d['paid']) {
            $following=$d['seen']!==null;
            $tools.=actionBtn($following?'download-unfollow':'download-follow',$id,$following?'Unfollow download':'Follow download','bell');
            $changes=downloadChangeLabels($d);
            if ($changes!=='') echo '<p class="notice">'.cxHtml('Since your last visit').' · '.$changes.'</p>';
            if (($_SERVER['REQUEST_METHOD']??'')==='GET') markDownloadSeen($d);
        }
        titleBar($d['title'],$tools.downloadFollowingLink($collections));
        if (!$d['hidden'] && !$d['paid']) echo addonRender('download.top',['download'=>
            array_intersect_key($d,array_flip(['id','title','collection','author','updated','hits']))]);
        $byline=downloadBylines([$d])[$id]??'';
        echo '<div class="file-layout"><article class="card pad file-description">';
        echo downloadBadges($d);
        if ($byline!=='') echo '<div class="muted">'.$byline.'</div>';
        if ($d['hidden'] || $d['paid']) echo '<p class="notice">'.cxHtml('Restricted listing. Review access before publishing.').'</p>';
        if (!$d['hidden'] && !$d['paid']) {
            $stats=one("SELECT COUNT(*) total,COUNT(CASE WHEN kind='review' THEN 1 END) reviews,
                AVG(rating) average FROM feedback f WHERE f.download=? AND f.state='published' AND ".FEEDBACK_ROOT,[$id]);
            if ($stats['total']) {
                echo '<div class="row tools">';
                if ($stats['average']!==null) echo '<a class="badge" href="?p=downloads&amp;id='.$id.'&amp;filter=review#feedback">★ '.number_format((float)$stats['average'],1).'/5</a>';
                echo '<a href="?p=downloads&amp;id='.$id.'&amp;filter=review#feedback">'.cxHtml('Reviews').' · '.number_format($stats['reviews']).'</a>'.
                    '<a href="?p=downloads&amp;id='.$id.'&amp;filter=comment#feedback">'.cxHtml('Comments').' · '.number_format($stats['total']-$stats['reviews']).'</a></div>';
            }
        }
        if ($me) echo '<small>Administrators can see signed-in downloads and external redirects'.
            (setting('download_reader_history')==='all'?' in the retained history.':' for 30 days.').'</small>';
        attachments('download',$id);
        ExternalPackages::render($d);
        echo '<div class="body">'.bodyHtml($d['description'],videosOnly:true).'</div>';
        if ($d['topic']) {
            $topic=one('SELECT board,hidden FROM topics WHERE id=?',[$d['topic']]);
            if ($topic && isset($boards[$topic['board']]) && !$topic['hidden']) echo '<p><a class="more" href="?p=topic&amp;id='.$d['topic'].'">'.cxHtml('Join the discussion').' →</a></p>';
        }
        echo '</article>';
        fileSummary($d);
        echo '</div>';
        feedbackPanel('download',$id);
        return;
    }
    ensure(!$cat || isset($collections[$cat]),'Category unavailable.',404);
    $q=param('q');
    // Let ordinary browsing use the catalog index without case-folding
    // every title. A selected category has already passed the scope check.
    $cond=$cat?'collection=?':"collection IN ($scope)";
    $params=$cat?[$cat]:[];
    $cond.=$admin?' AND hidden<>4':' AND hidden=0 AND paid=0';
    if ($q!=='') $cond.=' AND '.downloadSearchClause($q,$params);
    $featured=param('filter')==='featured';
    if ($featured) $cond.=" AND $feature=1";
    $toggle=['p'=>'downloads'];
    if ($cat) $toggle['category']=$cat;
    if ($q!=='') $toggle['q']=$q;
    if (!$featured) $toggle['filter']='featured';
    $switch='<a class="btn soft" href="?'.esc(http_build_query($toggle)).'">'.cxHtml($featured?'All downloads':'Featured').'</a>';
    titleBar($collections[$cat]['name']??cxText('Downloads'),$switch.MemberPackages::link($collections).downloadFollowingLink($collections));
    if ($featured) echo '<p class="notice">'.cxHtml('Showing featured downloads').'</p>';
    echo '<form class="row filters"><input type="hidden" name="p" value="downloads">'.($featured?'<input type="hidden" name="filter" value="featured">':'').'<select aria-label="'.cxHtml('Category').'" name="category">'.options([0=>cxText('All categories')]+array_column($collections,'name','id'),$cat).'</select><input type="search" placeholder="'.cxHtml('Find a download').'" aria-label="'.cxHtml('Find a download').'" name="q" value="'.esc($q).'"><button class="primary">'.cxHtml('Filter').'</button></form>';
    $pages=pageCount(value("SELECT COUNT(*) FROM downloads d WHERE $cond",$params));
    pagination($pages,'Top');
    // Keep the ordinary index-backed order when the site has no pins.
    $order=value("SELECT 1 FROM settings WHERE name LIKE 'download_pin_%' AND value='1' LIMIT 1")?'pinned DESC,':'';
    $list=rows("SELECT id,title,collection,version,updated,hits,views,hidden,paid,$pin pinned,$feature featured
        FROM downloads d WHERE $cond ORDER BY {$order}updated DESC,id DESC LIMIT ".PAGE." OFFSET $offset",$params);
    $ratings=[];
    $visible=array_column(array_filter($list,static fn($d)=>!$d['hidden'] && !$d['paid']),'id');
    if ($visible) {
        $ids=implode(',',array_map('intval',$visible));
        $ratings=array_column(rows("SELECT download,AVG(rating) average FROM feedback WHERE state='published' AND rating IS NOT NULL AND download IN ($ids) GROUP BY download"),'average','download');
    }
    echo '<div class="card list">';
    if (!$list) echo '<p class="empty">'.cxHtml('No downloads found.').'</p>';
    $bylines=downloadBylines($list);
    foreach($list as $d) {
        echo '<div class="line row download-row"><span class="tile">'.icon('layers').'</span><div class="grow"><b><a class="file-title" href="?p=downloads&amp;id='.$d['id'].'">'.esc($d['title']).'</a></b> '.esc($d['version']);
        echo downloadBadges($d);
        if (isset($ratings[$d['id']])) echo ' <span class="badge">★ '.number_format((float)$ratings[$d['id']],1).'/5</span>';
        if ($d['hidden'] || $d['paid']) echo '<span class="badge">'.cxHtml('Restricted').'</span>';
        $byline=$bylines[$d['id']]??'';
        echo '<div class="muted">'.($byline!==''?$byline.' · ':'').downloadTotals($d).'</div></div><span class="muted">'.ago($d['updated']).'</span></div>';
    }
    echo '</div>';pagination($pages);
}
function migrationPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar('Migration review','<a class="btn soft" href="?p=admin">Administration</a>');
    $import=one('SELECT version,completed FROM imports');
    if (!$import) {
        echo '<section class="card pad"><h2>No imports yet</h2>'.
            '<p>After an import, review forum access, download permissions and imported content here.</p>'.
            '<a class="btn soft" href="?p=imports">'.cxHtml('Import forums').'</a></section>';
        return;
    }
    echo '<p>Imported '.gmdate('Y-m-d H:i',$import['completed']).' UTC. Review forum and download permissions before opening registration.</p>';
    echo '<div class="columns admin"><div class="stack"><section class="card pad"><h2>Forum access</h2>';
    foreach (rows('SELECT b.id,b.name,b.access,a.restricted,a.visible,a.readable,a.topics,a.replies FROM boards b LEFT JOIN source_acl a ON a.board=b.id ORDER BY b.position,b.id') as $b) {
        echo '<details class="review"><summary>'.esc($b['name']).' <span class="badge">'.esc($b['access']).'</span></summary>';
        if ($b['restricted']??1) echo '<p>Restricted or unknown source rules. Review manually.</p>';
        echo '<p class="muted">Original group IDs for viewing, reading, creating topics and replying</p>';
        foreach (['visible','readable','topics','replies'] as $key) echo '<p class="muted">'.ucfirst($key).' · '.esc($b[$key]??'Unknown').'</p>';
        echo '<a class="more" href="?p=admin&amp;id='.$b['id'].'#form">Edit forum access</a></details>';
    }
    echo '</section><section class="card pad"><h2>Download categories</h2>';
    foreach (rows('SELECT * FROM collections ORDER BY name') as $cat) {
        echo '<details class="review"><summary>'.esc($cat['name']).' <span class="badge">'.esc($cat['access']).'</span></summary>';
        echo form('collection',$cat['id']).'<label>Audience<select name="access">'.options(['admin'=>'Administrators','members'=>'Signed-in members','public'=>'Everyone'],$cat['access']).'</select></label><small>Parent restrictions apply. Paid and hidden records remain private.</small><button class="soft">Save audience</button></form></details>';
    }
    echo '</section></div><aside class="stack"><section class="card pad"><h2>Imported records</h2>';
    foreach (rows('SELECT kind,count(*) n FROM legacy GROUP BY kind') as $r) echo '<div class="stat row"><span>'.esc(ucfirst($r['kind'])).'</span><b>'.number_format($r['n']).'</b></div>';
    echo '</section><section class="card pad"><h2>Linked files</h2>';
    foreach (rows('SELECT root,state,count(*) n FROM media GROUP BY root,state ORDER BY root') as $r) echo '<div class="stat row"><span>'.esc($r['root'].' · '.$r['state']).'</span><b>'.number_format($r['n']).'</b></div>';
    echo '</section><section class="card pad"><h2>Source group IDs</h2>';
    foreach (rows("SELECT l.source_id,g.name FROM legacy l JOIN teams g ON g.id=l.local_id WHERE l.kind='groups' ORDER BY g.name") as $g)
        echo '<div class="stat row"><span>'.esc($g['name']).'</span><b>'.esc($g['source_id']).'</b></div>';
    echo '</section></aside></div>';
}
