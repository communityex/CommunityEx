<?php
declare(strict_types=1);
require_once __DIR__.'/ExternalPackages.php';

function downloadPeriodLabels(): array {
    $choices=['all'=>cxText('All time'),'today'=>cxText('Today')];
    foreach ([7,30,365] as $days) $choices[$days]=cxText('Last {days} days',['days'=>$days]);
    return $choices;
}

function downloadPeriod(mixed $requested): string {
    $choices=downloadPeriodLabels();
    if (is_string($requested) && isset($choices[$requested])) return $requested;
    $default=setting('block_download_period','all');
    return isset($choices[$default])?$default:'all';
}

// Lifetime counts include guests. This separate member record never
// stores an address, browser ID, file path, remote URL or guest identity.
function recordMemberTransfer(int $listing,bool $handoff=false): void {
    global $me;
    if (empty($me['id'])) return;
    query('INSERT INTO download_receipts(listing,reader_id,recorded,handoff)
        SELECT ?,id,?,? FROM users WHERE id=? AND blocked=0',
        [$listing,time(),(int)$handoff,(int)$me['id']]);
}
function pruneMemberTransfers(): int {
    if (setting('download_reader_history')==='all') return 0;
    return query('DELETE FROM download_receipts WHERE recorded<?',[time()-30*86400])->rowCount();
}

// Count only complete package responses. Imported totals remain independent.
function recordDownload(int $listing,int $file,int $day): void {
    atomic(static function() use($listing,$file,$day) {
        $changed=query("UPDATE downloads SET hits=hits+1
            WHERE id=? AND hidden=0 AND paid=0
            AND EXISTS (SELECT 1 FROM files f LEFT JOIN media m ON m.file=f.id
                WHERE f.id=? AND f.download=downloads.id
                AND ((m.file IS NULL AND f.digest IS NOT NULL) OR m.root='downloads'))",[$listing,$file]);
        if (!$changed->rowCount()) return;
        recordDownloadDay($listing,$day);
        recordMemberTransfer($listing);
    });
}

function recordDownloadDay(int $listing,int $day): void {
    query('INSERT INTO download_daily(download,day,hits) VALUES(?,?,1)
        ON CONFLICT(download,day) DO UPDATE SET hits=hits+1',[$listing,$day]);
}

function topDownloadItems(array $collections,string $period,int $today): array {
    if (!$collections) return [];
    $scope=implode(',',array_map('intval',array_keys($collections)));
    $hits='d.hits';
    $join='';
    $params=[];
    if ($period!=='all') {
        // Include today and the preceding N-1 UTC dates. A future date never
        // contributes, even if the source export came from a misconfigured clock.
        $days=match ($period) {'today'=>1,'7'=>7,'30'=>30,'365'=>365};
        $params=[$today-$days+1,$today];
        $join='JOIN (SELECT download,SUM(hits) total FROM download_daily
            WHERE day BETWEEN ? AND ? GROUP BY download HAVING SUM(hits)>0) recent ON recent.download=d.id';
        $hits='recent.total';
    }

    // Rely on the media scan for the sidebar. Opening a link rechecks the
    // file and its audience without making the homepage probe a media share.
    $states=allowDifferentSizes()?"'present','verified','image variant','size mismatch'":"'present','verified','image variant'";
    $available="m.state IN ($states) AND (m.state<>'verified' OR length(m.sha256)=64)";
    // Catalogue access is independent of permission to fetch a file. Rank
    // visible imported listings without fetching or exposing a preview image.
    $browse=[];
    foreach (query("SELECT name FROM settings WHERE name LIKE 'imported_catalog_%' AND value='listings'") as $r) {
        if (preg_match('/^imported_catalog_([1-9]\d*)$/D',$r['name'],$m) && isset($collections[(int)$m[1]])) $browse[]=(int)$m[1];
    }
    $catalog=implode(',',$browse)?:'0';
    $external=ExternalPackages::countSql();
    $items=rows("SELECT d.id,d.title,d.version,d.views,$hits AS hits,
        CASE WHEN d.collection IN ($catalog) THEN 1 ELSE 0 END AS listing_only,
        CASE WHEN d.collection IN ($catalog) THEN NULL ELSE (SELECT f.id FROM files f JOIN media m ON m.file=f.id WHERE f.download=d.id AND m.root='screenshots'
            AND $available AND f.bytes BETWEEN 1 AND 12582912 ORDER BY f.id LIMIT 1) END AS preview
        FROM downloads d $join
        WHERE d.hidden=0 AND d.paid=0 AND d.collection IN ($scope)
        AND ((d.collection IN ($catalog) AND EXISTS (SELECT 1 FROM legacy l WHERE l.kind='downloads' AND l.local_id=d.id))
          OR $external>0 OR EXISTS (SELECT 1 FROM files f LEFT JOIN media m ON m.file=f.id
            WHERE f.download=d.id AND f.bytes>0 AND ((m.root='downloads' AND $available)
                OR (m.file IS NULL AND f.digest IS NOT NULL))))
        ORDER BY $hits DESC,d.id LIMIT 5",$params);
    // Preserve database ranking precision before formatting counts in the panel.
    foreach ($items as $key=>$item) $items[$key]['hits']=(int)$item['hits'];
    return $items;
}

function downloadPeriodLinks(string $period,string $title): void {
    global $route,$id,$page;
    $target='?p=home';
    if (($route??null)==='board' && ($id??0)>0) {
        $target='?p=board&id='.(int)$id;
        if (($page??1)>1) $target.='&page='.(int)$page;
        if (in_array($_GET['per_page']??'',['10','20','40'],true)) $target.='&per_page='.$_GET['per_page'];
        if (in_array($_GET['filter']??'',['featured','trash'],true)) $target.='&filter='.$_GET['filter'];
    }
    echo '<nav class="download-periods" aria-label="'.cxHtml('{title} period',['title'=>$title]).'">';
    foreach (downloadPeriodLabels() as $key=>$label) {
        $href=$target.'&period='.$key.'#top-downloads';
        $active=(string)$key===$period?' aria-current="true"':'';
        $text=is_int($key)?cxHtml('{days}d',['days'=>$key]):esc($label);
        echo '<a href="'.esc($href).'" aria-label="'.esc($label).'" title="'.esc($label).'"'.$active.'>'.$text.'</a>';
    }
    echo '</nav>';
    if ($period!=='all') echo '<small class="download-window">'.esc(downloadPeriodLabels()[$period]).' · UTC</small>';
}
