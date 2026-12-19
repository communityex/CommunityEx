<?php
declare(strict_types=1);

// One row per edited listing, independent of the number of followers. The
// revision distinguishes multiple changes in a single second. No old titles,
// descriptions, access lists or package paths are retained.
function recordDownloadEdit(int $id,bool $version,bool $details,bool $package): void {
    if (!$version && !$details && !$package) return;
    query('INSERT INTO download_changes(download,revision,version_edit,details_edit,package_edit,changed)
        VALUES(?,1,?,?,?,?) ON CONFLICT(download) DO UPDATE SET
        version_edit=CASE WHEN excluded.version_edit THEN revision+1 ELSE version_edit END,
        details_edit=CASE WHEN excluded.details_edit THEN revision+1 ELSE details_edit END,
        package_edit=CASE WHEN excluded.package_edit THEN revision+1 ELSE package_edit END,
        revision=revision+1, changed=excluded.changed',[$id,(int)$version,(int)$details,(int)$package,time()]);
}

function downloadFollowScope(array $collections): string {
    $ids=implode(',',array_map('intval',array_keys($collections)))?:'0';
    return "d.collection IN ($ids) AND d.hidden=0 AND d.paid=0";
}

function downloadFollowAction(string $action,int $id): string {
    global $me;
    $uid=member();
    $scope=downloadFollowScope(collectionsFor($me));
    $d=one("SELECT d.id,COALESCE(c.revision,0) AS revision FROM downloads d
        LEFT JOIN download_changes c ON c.download=d.id WHERE d.id=? AND $scope",[$id]);
    ensure($d,'Download not found.',404);
    if ($action==='download-follow') {
        // Retrying an old Follow action cannot erase an unread change.
        query('INSERT OR IGNORE INTO download_follows(user,download,seen,followed) VALUES(?,?,?,?)',[$uid,$id,$d['revision'],time()]);
        $_SESSION['notice']='Following this download. Check Following downloads for updates.';
    } else {
        ensure($action==='download-unfollow','Unknown follow action.',400);
        query('DELETE FROM download_follows WHERE user=? AND download=?',[$uid,$id]);
        $_SESSION['notice']='Stopped following this download.';
    }
    if (field('from',12,false)==='list') {
        $page=max(1,min(1000000,(int)field('page',7,false)));
        $updates=field('filter',12,false)==='updated';
        return '?p=following-downloads'.($updates?'&filter=updated':'').($page>1?'&page='.$page:'');
    }
    return '?p=downloads&id='.$id;
}

function downloadChangeLabels(array $row): string {
    if ($row['seen']===null || $row['seen']>=$row['revision']) return '';
    $labels=[];
    foreach (['version_edit'=>'New version','package_edit'=>'Package added','details_edit'=>'Listing edited'] as $field=>$label) {
        if ($row[$field]>$row['seen']) $labels[]=cxHtml($label);
    }
    return implode(' · ',$labels);
}

// Capture the revision together with the listing. A release saved while this
// request renders must remain unread on the next visit.
function markDownloadSeen(array $row): void {
    global $me;
    if (!$me || $row['paid'] || $row['hidden'] || $row['seen']===null || $row['seen']>=$row['revision']) return;
    query('UPDATE download_follows SET seen=? WHERE user=? AND download=? AND seen<?',
        [$row['revision'],$me['id'],$row['id'],$row['revision']]);
}

function downloadFollowingLink(?array $collections=null): string {
    global $me;
    if (!$me) return '';
    $count=0;
    if (value('SELECT 1 FROM download_follows WHERE user=? LIMIT 1',[$me['id']])) {
        $scope=downloadFollowScope($collections??collectionsFor($me));
        $count=(int)value("SELECT COUNT(*) FROM download_follows f JOIN downloads d ON d.id=f.download
            JOIN download_changes c ON c.download=d.id WHERE f.user=? AND c.revision>f.seen AND $scope",[$me['id']]);
    }
    return '<a class="btn soft" href="?p=following-downloads">'.icon('bell',16).cxHtml('Following downloads').
        ($count?' <span class="badge">'.number_format($count).' '.cxHtml('updated').'</span>':'').'</a>';
}

function downloadFollowsPage(): void {
    global $me,$page,$offset;
    $uid=member();
    $collections=collectionsFor($me);
    $filter=param('filter','all');
    ensure(in_array($filter,['all','updated'],true),'Choose all downloads or updates.',400);
    $scope=downloadFollowScope($collections);
    $from=" FROM download_follows f JOIN downloads d ON d.id=f.download
        LEFT JOIN download_changes c ON c.download=f.download WHERE f.user=? AND $scope";
    $counts=one("SELECT COUNT(*) total,CAST(COALESCE(SUM(c.revision>f.seen),0) AS INTEGER) updates".$from,[$uid]);
    $pages=pageCount($counts[$filter==='updated'?'updates':'total']);
    if ($filter==='updated') $from.=' AND c.revision>f.seen';
    $items=rows('SELECT d.id,d.title,d.collection,d.version,d.updated,f.seen,c.version_edit,c.package_edit,c.details_edit,
        COALESCE(c.revision,0) revision,COALESCE(c.changed,d.updated) changed'.$from.
        ' ORDER BY (COALESCE(c.revision,0)>f.seen) DESC,changed DESC,d.id DESC LIMIT '.PAGE.' OFFSET '.$offset,[$uid]);
    titleBar(cxText('Following downloads'),'<a class="btn soft" href="?p=following">'.cxHtml('Following topics').'</a>'.
        '<a class="btn primary" href="?p=downloads">'.cxHtml('Browse downloads').'</a>');
    echo '<p class="muted">'.cxHtml('Only you can see this list. Open a listing to mark its changes seen. Optional email alerts are managed in Account settings.').'</p>';
    echo '<nav class="tools" aria-label="'.cxHtml('Filter followed downloads').'">';
    foreach (['all'=>cxHtml('All').' ('.number_format($counts['total']).')','updated'=>cxHtml('Updated').' ('.number_format($counts['updates']).')'] as $key=>$label) {
        echo '<a class="btn '.($filter===$key?'primary" aria-current="page':'soft').'" href="?p=following-downloads&amp;filter='.$key.'">'.$label.'</a>';
    }
    echo '</nav>';
    pagination($pages,'Top');
    echo '<section class="card list" aria-label="'.cxHtml('Your downloads').'">';
    if (!$items) echo '<p class="empty">'.($filter==='updated'?cxHtml('No new changes in your followed downloads.'):
        cxHtml('Open a download and choose Follow download to keep track of releases.')).'</p>';
    foreach ($items as $item) {
        $label=downloadChangeLabels($item);
        echo '<div class="line row"><span class="tile">'.icon('layers').'</span><div class="grow">'.
            '<a class="subject" href="?p=downloads&amp;id='.$item['id'].'">'.esc($item['title']).'</a>'.
            ($label?'<span class="badge">'.$label.'</span>':'').
            '<div class="muted">'.esc($collections[$item['collection']]['name']).
            ($item['version']?' · '.cxHtml('Version').' '.esc($item['version']):'').' · '.ago($item['changed']).'</div>'.
            form('download-unfollow',$item['id'],'inline').'<input type="hidden" name="from" value="list">'.
            '<input type="hidden" name="filter" value="'.esc($filter).'"><input type="hidden" name="page" value="'.$page.'">'.
            '<button class="plain" aria-label="'.cxHtml('Unfollow').' '.esc($item['title']).'">'.cxHtml('Unfollow').'</button></form></div></div>';
    }
    echo '</section>';
    pagination($pages);
}
