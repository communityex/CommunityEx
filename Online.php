<?php
declare(strict_types=1);

// Guest counts reuse the short-lived expiry table. A random marker exists
// only for this session. It conveys no address, account, session ID or URL.
function onlinePolicy(): string {
    $mode=setting('online_visibility','all');
    return in_array($mode,['all','members','off'],true)?$mode:'off';
}
function onlineWindow(): int {
    return function_exists('onlineMinutes')?onlineMinutes():15;
}
function importedDirectoryPolicy(): string {
    $mode=setting('imported_directory','private');
    return in_array($mode,['members','public'],true)?$mode:'private';
}

// An imported picture can accompany an already-readable contribution without
// opening the member's full profile or allowing raw file downloads.
function importedPortraitVisible(int $id): bool {
    return $id>1 && (importedPortraits([$id])[$id]??false);
}

// Resolve a whole page of authors in one round trip. Negative results are
// scoped to this GET, viewer and board set just like positive ones.
function importedPortraits(array $ids): array {
    global $me,$boards;
    if (!$ids || !$boards) return [];
    // One read-only page can render hundreds of names. Read the two switches
    // once for that page only. The current viewer and board checks stay below.
    static $pagePolicy=null;
    $read=PHP_SAPI!=='cli' && ($_SERVER['REQUEST_METHOD']??'')==='GET';
    if (!$read || $pagePolicy===null) {
        $mode=setting('imported_portraits','0')==='1'?importedDirectoryPolicy():'private';
        if ($read) $pagePolicy=$mode;
    } else $mode=$pagePolicy;
    if ($mode!=='public' && !($mode==='members' && $me)) return [];
    static $known=[], $sourceScope=null, $lastBoards=null, $viewer=null, $scope='';
    if (!$read || $lastBoards!==$boards || $viewer!==($me['id']??0)) {
        $known=[];
        $lastBoards=$read?$boards:null;
        $viewer=$me['id']??0;
        $scope=implode(',',array_map('intval',array_keys($boards)));
    }
    $pending=[];
    foreach ($ids as $id) if ((int)$id>1 && !isset($known[(int)$id])) $pending[(int)$id]=false;
    if (!$pending) return $known;
    // Decode the imported group definitions once per GET. Each author's
    // membership, profile and accessible contributions still need checking.
    $groups=$read?($sourceScope??=importedDirectoryScope()):importedDirectoryScope();
    foreach (array_chunk(array_keys($pending),256) as $chunk) {
        $list=implode(',',$chunk);
        foreach (rows("SELECT id FROM users WHERE id IN ($list) AND blocked=0 AND listed=0 AND password IS NULL
            AND email IS NOT NULL AND public_stats=1 AND instr(name,'@')=0
            AND EXISTS(SELECT 1 FROM legacy WHERE kind='members' AND local_id=users.id)
            AND EXISTS(SELECT 1 FROM posts p JOIN topics t ON t.id=p.topic WHERE p.author=users.id
                AND p.hidden=0 AND t.hidden=0 AND t.archived=0 AND t.board IN ($scope))
            AND $groups") as $row) $pending[$row['id']]=true;
    }
    $known+=$pending;
    return $known;
}

// Only source groups explicitly present in the original member list can
// contribute a name. An unknown primary group or concealed group fails closed.
function importedDirectoryScope(): string {
    if (!value("SELECT 1 FROM imports WHERE source='mysql-backup'")) return '1';
    $groups=[];
    foreach (query("SELECT local_id,original FROM legacy WHERE kind='groups'") as $row) {
        $g=json_decode($row['original'],true,32)['original']??[];
        if (($g['g_hide_from_list']??'')==='0' && ($g['g_view_board']??'')==='1') $groups[]=(int)$row['local_id'];
    }
    if (!$groups) return '0=1';
    $ids=implode(',',$groups);
    return "EXISTS (SELECT 1 FROM membership WHERE membership.user=users.id AND main=1 AND team IN ($ids))";
}

function onlineAdminField(): void {
    echo '<label>'.cxHtml('Who’s online').'<select name="online_visibility">'.
        options(['all'=>cxText('Members and guest count'),'members'=>cxText('Members only'),'off'=>cxText('Off')],onlinePolicy()).
        '</select></label>';
    echo '<label>Imported display names<select name="imported_directory">'.
        options(['private'=>'Administrators only','members'=>'Signed-in members','public'=>'Everyone'],importedDirectoryPolicy()).
        '</select><small>Private profiles, blocked accounts and email-like names stay hidden.</small></label>';
    echo box('imported_portraits','Show imported author photos and activity cards',setting('imported_portraits','0')==='1').
        '<small>Uses the directory audience. Cards show only the display name, photo and topics the reader can already access.</small>';
}
function saveOnlinePolicy(): void {
    if (isset($_POST['imported_directory'])) {
        $mode=field('imported_directory',10);
        ensure(in_array($mode,['private','members','public'],true),'Invalid member directory setting.');
        configure('imported_directory',$mode);
        configure('imported_portraits',isset($_POST['imported_portraits'])?'1':'0');
    }
    if (!isset($_POST['online_visibility'])) return;
    $mode=field('online_visibility',10);
    ensure(in_array($mode,['all','members','off'],true),'Invalid visibility setting.');
    configure('online_visibility',$mode);
    if ($mode!=='all') query("DELETE FROM limits WHERE bucket GLOB 'online:*'");
}
function forgetOnlineGuest(): void {
    global $db;
    if (isset($_SESSION['guest_marker']) && $db instanceof PDO)
        query('DELETE FROM limits WHERE bucket=?',['online:'.$_SESSION['guest_marker']]);
    unset($_SESSION['guest_marker'],$_SESSION['guest_refresh']);
}
function touchOnlineGuest(): void {
    global $me;
    if ($me || ($_SERVER['REQUEST_METHOD']??'')!=='GET' || ($_SESSION['guest_refresh']??0)>time()) return;
    if (onlinePolicy()!=='all') return;
    $now=time();
    $marker=$_SESSION['guest_marker']??=bin2hex(random_bytes(16));
    // Extending an existing marker cannot increase the number of rows. Only
    // new visitors need the installation lock and the bounded insert below.
    global $db;
    if (isMysql($db) && isset($_SESSION['guest_refresh']) && !$db->inTransaction()) {
        try {
            if (query('UPDATE limits SET expires=? WHERE bucket=?',[$now+3600,'online:'.$marker])->rowCount()) {
                $_SESSION['guest_refresh']=$now+60;
                return;
            }
        } catch (PDOException $e) {
            if (!in_array($e->errorInfo[1]??0,[1205,1213],true)) throw $e;
            $_SESSION['guest_refresh']=$now+5;
            return;
        }
    }
    // The guest count and insert must run in sequence on MySQL. Two simultaneous
    // INSERT ... SELECT statements can otherwise deadlock on the same index range.
    $refresh=static function() use ($marker,$now): void {
        if (random_int(1,80)===1) query("DELETE FROM limits WHERE bucket GLOB 'online:*' AND expires<=?",[$now]);
        query("INSERT INTO limits(bucket,hits,expires)
            SELECT ?,1,? WHERE (SELECT COUNT(*) FROM limits WHERE bucket GLOB 'online:*')<10000
            ON CONFLICT(bucket) DO UPDATE SET expires=excluded.expires",['online:'.$marker,$now+3600]);
    };
    if (isMysql($db) && !$db->inTransaction()) {
        try {
            atomic($refresh);
        } catch (PDOException $e) {
            // Only this optional counter may be deferred. Never suppress a
            // failed throttle, login, post, or an unrelated database error.
            if (!in_array($e->errorInfo[1]??0,[1205,1213],true)) throw $e;
            $_SESSION['guest_refresh']=$now+5;
            return;
        }
    } else {
        $refresh();
    }
    $_SESSION['guest_refresh']=$now+60;
}
// A backup can carry a last visit just minutes before migration. For imported
// profiles, only a visit after the import completed counts as local activity.
function visibleActivityScope(int $now,bool $day): string {
    $since=$now-($day?86400:60*onlineWindow());
    return "listed=1 AND blocked=0 AND public_stats=1 AND seen>$since AND seen<=$now
        AND (seen>(SELECT COALESCE(MAX(completed),0) FROM imports)
             OR NOT EXISTS(SELECT 1 FROM legacy WHERE kind='members' AND local_id=users.id))";
}
function onlinePanel(bool $directory=false,bool $home=false): void {
    global $admin,$route;
    // The forum front page has a single summary above the board list even
    // when member statistics are absent or the sidebar stacks on mobile.
    if (!$directory && !$home && ($route??'')==='home') return;
    $mode=onlinePolicy();
    if ($mode==='off') return;
    $minutes=onlineWindow();
    $now=time();
    $since=$now-60*$minutes;
    $scope=visibleActivityScope($now,true);
    $counts=one("SELECT COUNT(*) active,COUNT(CASE WHEN seen>? THEN 1 END) recent FROM users WHERE $scope",[$since]);
    $guests=$mode==='all'?(int)value("SELECT COUNT(*) FROM limits WHERE bucket GLOB 'online:*' AND expires>?",[$since+3600]):0;
    echo '<section class="presence card" aria-label="'.cxHtml('Who’s online').'"><div class="presence-line">'.
        '<a class="presence-title" href="?p=members&amp;filter=online">'.cxHtml('Who’s online').'</a>'.
        '<span><b>'.cxHtml('Members').'</b> '.(int)$counts['recent'];
    if ($mode==='all') echo ' · <b>'.cxHtml('Guests').'</b> '.$guests;
    echo '</span><span class="muted">'.cxHtml('Active in the last {minutes} minutes',['minutes'=>$minutes]).'</span></div>'.
        '<div class="presence-line"><a class="presence-day" href="?p=members&amp;filter=active">'.cxHtml('Active in 24h').
        ' <strong>'.(int)$counts['active'].'</strong> '.icon('next',14).'</a>';
    if (!$directory) {
        $names=[];
        foreach (rows("SELECT id,name FROM users WHERE $scope ORDER BY seen DESC,id DESC LIMIT 6") as $r)
            $names[]='<a href="?p=member&amp;id='.(int)$r['id'].'">'.esc($r['name']).'</a>';
        if ($names) echo '<span class="presence-names">'.implode(' · ',$names).'</span>';
    }
    echo '</div>';
    // The admin flag is set by AdminSession::resolve after the separate sign-in.
    // Never fetch names or add private history to either public count.
    if ($admin && ($directory || $home) && value('SELECT 1 FROM imports LIMIT 1')) {
        $unlisted=value("SELECT COUNT(*) FROM users WHERE listed=0 AND blocked=0 AND public_stats=1
            AND seen>? AND seen<=? AND EXISTS(SELECT 1 FROM legacy WHERE kind='members' AND local_id=users.id)",[$now-86400,$now]);
        echo '<div class="presence-private muted">'.icon('lock',14).' '.cxHtml('Imported').' · '.cxHtml('Unlisted').
            ' · '.cxHtml('Active in 24h').' <strong>'.(int)$unlisted.'</strong></div>';
    }
    echo '</section>';
}
