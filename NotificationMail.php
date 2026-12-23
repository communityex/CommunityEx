<?php
declare(strict_types=1);
require_once __DIR__.'/AccountActivation.php';
require_once __DIR__.'/Seo.php';
require_once __DIR__.'/AdminNotices.php';
require_once __DIR__.'/Addons.php';

// Alert rows also drive the email digest. Apply a member's on-site choices
// when reading alerts so muting the bell never changes follows or email consent.
final class NotificationControl {
    private const DEFAULTS=['topics'=>true,'boards'=>true,'messages'=>true];
    private const ID='notification-control';

    public static function preferences(int $uid): array {
        $saved=json_decode(setting('am:'.self::ID.':'.$uid),true,4);
        $choices=self::DEFAULTS;
        foreach ($choices as $key=>$_) if (is_bool($saved[$key]??null)) $choices[$key]=$saved[$key];
        return $choices;
    }

    public static function options(): ?array {
        global $me;
        if (!$me) return null;
        try {return AddonCatalog::active()[self::ID]['state']['options']??null;}
        catch (Problem) {return null;}
    }

    public static function inApp(): array {
        global $me;
        $options=self::options();
        return $options?self::resolve((int)$me['id'],$options):self::DEFAULTS;
    }

    private static function resolve(int $uid,array $options): array {
        $result=self::preferences($uid);
        foreach ($result as $key=>$value) {
            $result[$key]=match ($options[$key]) {'on'=>true,'off'=>false,default=>$value};
        }
        return $result;
    }

    // The opening post belongs to a forum follow. Later posts are topic replies.
    public static function alertFilter(array $choices): string {
        if ($choices['topics'] && $choices['boards']) return '';
        if (!$choices['topics'] && !$choices['boards']) return ' AND 1=0';
        $op=$choices['boards']?'=':'<>';
        return " AND p.id$op(SELECT MIN(nc.id) FROM posts nc WHERE nc.topic=t.id)";
    }

    // The mail worker has no signed-in viewer. Resolve the actual recipient's
    // role and membership at dispatch, even for a previously confirmed digest.
    public static function mailPolicy(int $uid,string $role): array {
        $all=['topics','boards','downloads','staff'];
        $normal=['blocked'=>[],'options'=>null];
        $unavailable=['blocked'=>$all,'options'=>null];
        try {
            $state=AddonCatalog::registry()[self::ID]??null;
            if (empty($state['enabled'])) return $normal;
            // Validate just this package. Looking up the whole catalog once per
            // recipient would re-read unrelated add-ons for every digest.
            if (AddonCatalog::serverPaused() || setting('addons_paused','0')!=='0') return $normal;
            $package=AddonCatalog::package(self::ID);
            if ($state['requires'] || AddonCatalog::problems([self::ID=>$state],[self::ID=>$package])) return $unavailable;
        } catch (Problem) {return $unavailable;}
        $audience=$state['audience'];
        $applies=match ($audience) {
            'everyone','members'=>true,
            'staff'=>in_array($role,['admin','moderator'],true),
            'admin'=>$role==='admin',
            default=>preg_match('/^group-([1-9][0-9]*)$/D',$audience,$m) &&
                value('SELECT 1 FROM membership JOIN teams ON teams.id=membership.team WHERE user=? AND team=?',[$uid,(int)$m[1]])
        };
        if (!$applies) return $normal;
        $blocked=array_filter($all,static fn($key)=>$state['options']['mail-'.$key]==='off');
        return ['blocked'=>array_values($blocked),'options'=>$state['options']];
    }

    public static function digestLink(array $r,array $policy): string {
        if ($policy['options']) {
            $shown=self::resolve((int)$r['user'],$policy['options']);
            // A digest can include categories the member muted in the bell.
            if (($r['topics'] && !$shown['topics']) || ($r['boards'] && !$shown['boards'])) return '?p=following';
        }
        return '?p=alerts';
    }
}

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
        $blocked=NotificationControl::mailPolicy((int)$me['id'],$me['role'])['blocked'];
        $labels=['topics'=>'Replies to topics I follow','boards'=>'New topics in forums I follow',
            'downloads'=>'Changes to downloads I follow'];
        if ($me['role']==='admin') $labels['staff']='New work in the administration queues';
        $editable=array_diff(array_keys($labels),$blocked);
        if ($editable) echo '<p>'.cxHtml('Receive an email at your account address about unread activity, at most once an hour. Messages link back here without including the content.').'</p>'.form('notification-save');
        foreach ($labels as $key=>$label) {
            if (in_array($key,$blocked,true)) echo '<div class="muted">'.cxHtml($label).' · '.cxHtml('Off by site policy').'</div>';
            else echo box($key,cxText($label),!empty($row[$key]));
        }
        if ($editable) echo '<button class="primary">'.($active?cxHtml('Save email preferences'):cxHtml('Send a verification code')).'</button></form>';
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
        // Consent cannot be revived by later verifying a different mailbox.
        query('DELETE FROM settings WHERE name=?',['am:member-reminders:'.$uid]);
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
    foreach (NotificationControl::mailPolicy($uid,$user['role'])['blocked'] as $key)
        ensure(!isset($_POST[$key]),cxText('This email update is disabled by the site.'),403);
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
        WHERE a.user=? AND a.seen=0 AND (p.author IS NULL OR p.author<>a.user)
        AND p.id>? AND p.id<=? AND p.hidden=0 AND t.hidden=0 AND t.board IN ($scope)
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
    ensure((PHP_SAPI==='cli' || (class_exists(ScheduledTasks::class,false) && ScheduledTasks::executing('mail'))) && $db->inTransaction(),'Use the notification worker.');
    $now=time();
    $r=one("SELECT n.*,u.id,u.role,u.email,u.version FROM notification_mail n JOIN users u ON u.id=n.user
        WHERE n.user=? AND u.blocked=0 AND n.state IN ('pending','active') AND n.due<=?",[$uid,$now]);
    if (!$r || !notificationMailEnabled() || !activationMailbox((string)$r['email'])) return null;
    $base=seoSiteUrl();
    $settings=$base.'?p=settings#email-updates';
    $policy=NotificationControl::mailPolicy($uid,$r['role']);
    foreach ($policy['blocked'] as $key) $r[$key]=0;
    if ($r['state']==='pending') {
        // This could be a new request created after the worker selected jobs.
        if (!$verification || $r['expires']<=$now) return null;
        if (!$r['topics'] && !$r['boards'] && !$r['downloads'] && !($r['staff'] && $r['role']==='admin')) {
            query("DELETE FROM notification_mail WHERE user=? AND state='pending'",[$uid]);
            return null;
        }
        [$code,$digest]=$verification;
        query("UPDATE notification_mail SET digest=?,state='sent',expires=? WHERE user=?",
            [$digest,$now+900,$uid]);
        return [$r['email'],'Confirm CommunityEx email updates',
            "Your confirmation code is $code. It expires in 15 minutes.\r\nEnter it under Account settings on the site where you requested updates.\r\nIf you did not request this, ignore this message."];
    }
    [$post,$edit]=notificationCursors();
    $lines=[];$counts=[];
    if (notificationForumActivity($r,$post)) $lines[]='Unread forum activity '.$base.NotificationControl::digestLink($r,$policy);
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
    ensure((PHP_SAPI==='cli' || ($deliver===null && class_exists(ScheduledTasks::class,false) && ScheduledTasks::executing('mail'))) && !$db->inTransaction(),'Run the email worker from the command line.');
    ensure(notificationMailProvisioned(),'Email updates are disabled or the public HTTPS address is missing.');
    $result=['checked'=>0,'sent'=>0,'failed'=>0,'skipped'=>0];
    // A deliberate administrator pause is a healthy no-op for scheduled jobs.
    // notificationMailClaim checks again before reserving each recipient.
    if (setting('notification_mail_paused','0')!=='0') return $result+['paused'=>true];
    if (!$deliver) siteSender();
    query("DELETE FROM notification_mail WHERE state<>'active' AND expires<=?",[time()]);
    $queue=rows("SELECT user,state FROM notification_mail WHERE state IN ('pending','active') AND due<=?
        ORDER BY (state='pending') DESC,due,user LIMIT ".(PHP_SAPI==='cli'?100:3),[time()]);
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
