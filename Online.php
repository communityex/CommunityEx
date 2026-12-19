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
function onlineAdminField(): void {
    echo '<label>'.cxHtml('Who’s online').'<select name="online_visibility">'.
        options(['all'=>cxText('Members and guest count'),'members'=>cxText('Members only'),'off'=>cxText('Off')],onlinePolicy()).
        '</select></label>';
}
function saveOnlinePolicy(): void {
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
    // The guest count and insert must run in sequence on MySQL. Two simultaneous
    // INSERT ... SELECT statements can otherwise deadlock on the same index range.
    $refresh=static function() use ($marker,$now): void {
        if (random_int(1,80)===1) query("DELETE FROM limits WHERE bucket GLOB 'online:*' AND expires<=?",[$now]);
        query("INSERT INTO limits(bucket,hits,expires)
            SELECT ?,1,? WHERE (SELECT COUNT(*) FROM limits WHERE bucket GLOB 'online:*')<10000
            ON CONFLICT(bucket) DO UPDATE SET expires=excluded.expires",['online:'.$marker,$now+3600]);
    };
    global $db;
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
function onlinePanel(bool $directory=false): void {
    $mode=onlinePolicy();
    if ($mode==='off') return;
    $minutes=onlineWindow();
    $since=time()-60*$minutes;
    $scope='listed=1 AND blocked=0 AND public_stats=1 AND seen>?';
    $count=(int)value("SELECT COUNT(*) FROM users WHERE $scope",[$since]);
    $guests=$mode==='all'?(int)value("SELECT COUNT(*) FROM limits WHERE bucket GLOB 'online:*' AND expires>?",[$since+3600]):0;
    echo '<section class="card pad highlights community-panel"><h2>'.icon('globe').cxHtml('Who’s online').'</h2>'.
        '<p class="muted">'.cxHtml('Active in the last {minutes} minutes',['minutes'=>$minutes]).'</p>'.
        '<p><b>'.cxHtml('Members').'</b> '.$count;
    if ($mode==='all') echo ' · <b>'.cxHtml('Guests').'</b> '.$guests;
    echo '</p>';
    if (!$directory) {
        $names=[];
        foreach (rows("SELECT id,name FROM users WHERE $scope ORDER BY seen DESC,id DESC LIMIT 8",[$since]) as $r)
            $names[]='<a href="?p=member&amp;id='.(int)$r['id'].'">'.esc($r['name']).'</a>';
        if ($names) echo '<p>'.implode(' · ',$names).'</p>';
        echo '<a class="more" href="?p=members&amp;filter=online">'.cxHtml('Online members').icon('next',14).'</a>';
    }
    echo '</section>';
}
