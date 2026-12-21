<?php
declare(strict_types=1);
require_once __DIR__.'/AccountActivation.php';
require_once __DIR__.'/Seo.php';
require_once __DIR__.'/AdminNotices.php';

function notificationMailProvisioned(): bool {
    return getenv('CX_NOTIFICATION_MAIL')==='1' && mailControlsAllowed()
        && setting('maintenance')!=='1' && seoSiteUrl()!=='';
}

function notificationMailEnabled(): bool {
    return notificationMailProvisioned() && setting('notification_mail_paused','0')==='0';
}

function notificationMailControls(): void {
    global $me;
    $row=one('SELECT state,expires,topics,boards,downloads,staff FROM notification_mail WHERE user=?',[$me['id']]);
    $enabled=notificationMailEnabled() && activationMailbox((string)$me['email']);
    if (!$enabled && !$row) return;
    echo '<section class="card pad stack" id="email-updates"><h2>'.cxHtml('Email updates').'</h2>';
    if (!$enabled) {
        echo '<p>'.cxHtml('Email updates are paused. You can still stop them here.').'</p>';
    } elseif ($row && $row['state']!=='active' && $row['expires']>time()) {
        if ($row['state']==='pending') echo '<p>'.cxHtml('Your confirmation email is queued. Check back after the next mail run.').'</p>';
        else echo '<p>'.cxHtml('Use the eight-digit code sent to your account address. It expires after 15 minutes.').'</p>'.
            form('notification-confirm').'<label>'.cxHtml('Email verification code').'<input name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required></label>'.
            '<button class="primary">'.cxHtml('Confirm email updates').'</button></form>';
    } else {
        $active=($row['state']??'')==='active';
        echo '<p>'.cxHtml('Receive an email at your account address about unread activity, at most once an hour. Messages link back here without including the content.').'</p>'.
            form('notification-save').box('topics',cxText('Replies to topics I follow'),!empty($row['topics'])).
            box('boards',cxText('New topics in forums I follow'),!empty($row['boards'])).
            box('downloads',cxText('Changes to downloads I follow'),!empty($row['downloads']));
        if ($me['role']==='admin') echo box('staff',cxText('New work in the administration queues'),!empty($row['staff']));
        echo '<button class="primary">'.($active?cxHtml('Save email preferences'):cxHtml('Send a verification code')).'</button></form>';
    }
    if ($row) echo actionBtn('notification-stop',0,cxText('Stop email updates'));
    echo '</section>';
}

function notificationCursors(): array {
    return [(int)value('SELECT max(id) FROM posts'),(int)value('SELECT max(seq) FROM notification_edits')];
}

function notificationMailAction(string $action,int $uid): string {
    global $me,$db;
    ensure($db->inTransaction() && ($me['id']??null)===$uid,cxText('Account required.'),403);
    $back='?p=settings#email-updates';
    if ($action==='notification-stop') {
        query('DELETE FROM notification_mail WHERE user=?',[$uid]);
        $_SESSION['notice']=cxText('Email updates stopped.');
        return $back;
    }
    $user=one('SELECT role,email FROM users WHERE id=? AND version=? AND blocked=0',[$uid,$me['version']]);
    ensure(notificationMailEnabled() && $user && activationMailbox((string)$user['email']),
        cxText('Email updates are unavailable for this account.'),403);
    $old=one('SELECT * FROM notification_mail WHERE user=?',[$uid]);
    $now=time();
    if ($action==='notification-confirm') {
        ensure($old && $old['state']==='sent' && $old['expires']>$now,cxText('Request a new verification code.'),409);
        if (!password_verify(field('code',8),$old['digest'])) {
            // Commit failed attempts even when verification fails.
            if ($old['attempts']>=4) query('DELETE FROM notification_mail WHERE user=?',[$uid]);
            else query('UPDATE notification_mail SET attempts=attempts+1 WHERE user=?',[$uid]);
            $_SESSION['notice']=$old['attempts']>=4?cxText('Code expired. Request a new code.'):cxText('Code not accepted.');
            return $back;
        }
        [$post,$edit]=notificationCursors();
        query("UPDATE notification_mail SET state='active',digest=NULL,expires=0,attempts=0,due=?,post_cursor=?,download_cursor=? WHERE user=?",
            [$now,$post,$edit,$uid]);
        $_SESSION['notice']=cxText('Your email updates are confirmed.');
        return $back;
    }
    ensure($action==='notification-save',cxText('Unknown email action.'));
    $options=[];
    foreach (['topics','boards','downloads','staff'] as $k) $options[$k]=(int)isset($_POST[$k]);
    ensure(array_sum($options)>0,cxText('Choose at least one update or stop email updates.'));
    ensure(!$options['staff'] || $user['role']==='admin',cxText('Administrator required.'),403);
    if (($old['state']??'')==='active') {
        query('UPDATE notification_mail SET topics=?,boards=?,downloads=?,staff=? WHERE user=?',[...array_values($options),$uid]);
        $_SESSION['notice']=cxText('Email preferences saved.');
    } else {
        ensure(!$old || $old['expires']<=$now,cxText('A verification request is already pending.'),409);
        throttle('notify-address:'.strtolower($user['email']),3,3600);
        query('DELETE FROM notification_mail WHERE user=?',[$uid]);
        add('notification_mail',$options+['user'=>$uid,'state'=>'pending','expires'=>$now+86400,'due'=>$now]);
        $_SESSION['notice']=cxText('Verification queued. No updates will be mailed until you enter the code.');
    }
    return $back;
}

// Count only newly unread, still-followed records. Re-evaluate the entire
// audience at dispatch, even if a staff member moved a topic after posting.
function notificationForumActivity(array $r,int $last): bool {
    if ((!$r['topics'] && !$r['boards']) || $last<=$r['post_cursor']) return false;
    $scope=implode(',',array_map('intval',array_keys(accessible($r))))?:'0';
    $condition=[];
    if ($r['topics']) $condition[]='(EXISTS (SELECT 1 FROM follows f WHERE f.topic=t.id AND f.user=a.user)
        AND p.id<>(SELECT min(id) FROM posts WHERE topic=t.id))';
    if ($r['boards']) $condition[]='(EXISTS (SELECT 1 FROM board_follows f WHERE f.board=t.board AND f.user=a.user)
        AND p.id=(SELECT min(id) FROM posts WHERE topic=t.id))';
    return (bool)value("SELECT 1 FROM alerts a JOIN posts p ON p.id=a.post JOIN topics t ON t.id=p.topic
        WHERE a.user=? AND a.seen=0 AND p.author IS NOT a.user AND p.id>? AND p.id<=? AND p.hidden=0 AND t.hidden=0 AND t.board IN ($scope)
        AND (".implode(' OR ',$condition).') LIMIT 1',[$r['user'],$r['post_cursor'],$last]);
}
function notificationDownloadActivity(array $r,int $last): bool {
    if (!$r['downloads'] || $last<=$r['download_cursor']) return false;
    $scope=implode(',',array_map('intval',array_keys(collectionsFor($r))))?:'0';
    return (bool)value("SELECT 1 FROM download_follows f JOIN downloads d ON d.id=f.download
        JOIN download_changes c ON c.download=f.download JOIN notification_edits e ON e.download=f.download
        WHERE f.user=? AND e.seq>? AND e.seq<=? AND d.hidden=0 AND d.paid=0 AND d.collection IN ($scope)
        AND c.revision>f.seen LIMIT 1",[$r['user'],$r['download_cursor'],$last]);
}

function notificationMailClaim(int $uid,#[SensitiveParameter] ?array $verification): ?array {
    global $db;
    ensure(PHP_SAPI==='cli' && $db->inTransaction(),'Use the notification worker.');
    $now=time();
    $r=one("SELECT n.*,u.id,u.role,u.email,u.version FROM notification_mail n JOIN users u ON u.id=n.user
        WHERE n.user=? AND u.blocked=0 AND n.state IN ('pending','active') AND n.due<=?",[$uid,$now]);
    if (!$r || !notificationMailEnabled() || !activationMailbox((string)$r['email'])) return null;
    $base=seoSiteUrl();
    $settings=$base.'?p=settings#email-updates';
    if ($r['state']==='pending') {
        // This could be a new request created after the worker selected jobs.
        if (!$verification || $r['expires']<=$now) return null;
        [$code,$digest]=$verification;
        query("UPDATE notification_mail SET digest=?,state='sent',expires=? WHERE user=?",
            [$digest,$now+900,$uid]);
        return [$r['email'],'Confirm CommunityEx email updates',
            "Your confirmation code is $code. It expires in 15 minutes.\r\nEnter it under Account settings on the site where you requested updates.\r\nIf you did not request this, ignore this message."];
    }
    [$post,$edit]=notificationCursors();
    $lines=[];$counts=[];
    if (notificationForumActivity($r,$post)) $lines[]='Unread forum activity '.$base.'?p=alerts';
    if (notificationDownloadActivity($r,$edit)) $lines[]='Updated downloads '.$base.'?p=following-downloads&filter=updated';
    if ($r['staff'] && $r['role']==='admin') {
        $prior=json_decode($r['counts'],true,8,JSON_THROW_ON_ERROR);
        $increased=false;
        foreach (adminNoticeQueues() as $name=>$queue) {
            $counts[$name]=(int)$queue['count'];
            if ($counts[$name]>($prior[$name]??0)) $increased=true;
        }
        if ($increased) $lines[]='Administration updates '.$base.'?p=admin#admin-notices';
    }
    // Reserve before dispatch to prevent overlapping workers and ambiguous
    // transport failures from sending a digest more than once.
    query('UPDATE notification_mail SET post_cursor=?,download_cursor=?,counts=?,due=? WHERE user=?',
        [$post,$edit,json_encode($counts,JSON_THROW_ON_ERROR),$now+($lines?3600:300),$uid]);
    return $lines?[$r['email'],'CommunityEx updates',implode("\r\n",$lines)."\r\n\r\nChange or stop these emails in Account settings.\r\n".$settings]:null;
}

function processNotificationMail(?callable $deliver=null): array {
    global $db;
    ensure(PHP_SAPI==='cli' && !$db->inTransaction(),'Run the email worker from the command line.');
    ensure(notificationMailProvisioned(),'Email updates are disabled or the public HTTPS address is missing.');
    $result=['checked'=>0,'sent'=>0,'failed'=>0,'skipped'=>0];
    // A deliberate administrator pause is a healthy no-op for scheduled jobs.
    // notificationMailClaim checks again before reserving each recipient.
    if (setting('notification_mail_paused','0')!=='0') return $result+['paused'=>true];
    if (!$deliver) siteSender();
    query("DELETE FROM notification_mail WHERE state<>'active' AND expires<=?",[time()]);
    $queue=rows("SELECT user,state FROM notification_mail WHERE state IN ('pending','active') AND due<=?
        ORDER BY (state='pending') DESC,due,user LIMIT 100",[time()]);
    foreach ($queue as $item) {
        $uid=$item['user'];$result['checked']++;
        try {
            // Calculate expensive verification hashes before taking a write lock.
            $verification=null;
            if ($item['state']==='pending') {
                $code=(string)random_int(10000000,99999999);
                $verification=[$code,password_hash($code,PASSWORD_ARGON2ID)];
            }
            $letter=atomic(fn()=>notificationMailClaim($uid,$verification));
            if (!$letter) {$result['skipped']++;continue;}
            // Keep network I/O outside SQLite transactions. Never log a
            // recipient, code, transport response or notification content.
            $ok=($deliver??deliverCommunityEmail(...))(...$letter);
            $result[$ok?'sent':'failed']++;
        } catch (Throwable) {$result['failed']++;}
    }
    return $result;
}
