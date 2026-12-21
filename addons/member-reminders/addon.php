<?php
declare(strict_types=1);
require_once dirname(__DIR__,2).'/NotificationMail.php';

// An active notification subscription proves mailbox ownership. It never
// grants consent for a reminder. Stopping either subscription cancels it.
$prefix='am:member-reminders:';
$page='?p=addon&amp;slug=member-reminders';
$labels=[1=>'Inactive contributors',2=>'Never posted',3=>'Never returned'];
$subject='A reminder from your community';
$body=static fn(string $base): string=>"You asked for a reminder when you’ve been away. Catch up on recent discussions or start a new conversation.\r\n".
    $base."\r\n\r\nStop reminders in Account settings.\r\n".$base.'?p=settings#member-reminders';
$ready=static function(AddonContext $ctx): ?string {
    $state=AddonCatalog::active(true,true)[$ctx->id]['state']??null;
    return $state && in_array($state['audience'],['everyone','members'],true) && $state['options']===$ctx->options
        && notificationMailEnabled() ? $state['revision'] : null;
};

// Read contact details only inside the eligibility check or the delivery
// claim. Neither the queue, its preview nor the command output contains them.
$accounts=static function(array $ids): array {
    $out=[];
    $slots=implode(',',array_fill(0,count($ids),'?'));
    foreach (rows("SELECT u.id,u.email,u.version,u.joined,u.seen,u.last_login,
        (SELECT max(p.created) FROM posts p WHERE p.author=u.id) AS last_post
        FROM users u JOIN notification_mail n ON n.user=u.id
        WHERE u.id IN ($slots) AND u.blocked=0 AND u.role='member' AND u.joined>0
        AND n.state='active' AND (n.topics=1 OR n.boards=1 OR n.downloads=1)
        AND NOT EXISTS (SELECT 1 FROM legacy l WHERE l.kind='members' AND l.local_id=u.id)
        AND NOT EXISTS (SELECT 1 FROM privacy_cases c WHERE c.user=u.id AND c.status<>'declined'
            AND c.kind IN ('deletion','restriction','objection','withdrawal','limit'))",$ids) as $row)
        if (activationMailbox((string)$row['email'])) $out[(int)$row['id']]=$row;
    return $out;
};
$binding=static fn(array $account,string $base,string $nonce): string=>hash_hmac('sha256',
    $base."\0".$account['id']."\0".$account['email'],$nonce);
$valid=static function(?array $account,mixed $pref,string $base) use ($binding): bool {
    return $account && is_array($pref) && ($pref['version']??0)===(int)$account['version']
        && is_string($pref['nonce']??null) && ($pref['binding']??'')===$binding($account,$base,$pref['nonce'])
        && preg_match('/^[a-f0-9]{32}$/D',$pref['nonce']) && is_int($pref['since']??null)
        && $pref['since']>0 && $pref['since']<=(int)time() && is_int($pref['last']??null) && $pref['last']>=0;
};
$cohort=static function(array $opt,array $user,array $pref,int $now): int {
    if ($pref['last'] && $pref['last']>$now-$opt['cooldown']*86400) return 0;
    $seen=max((int)$user['joined'],(int)$user['seen'],(int)$user['last_login'],(int)$user['last_post']);
    $posted=$user['last_post']!==null;
    if (max($seen,$pref['since'])>$now-$opt[$posted?'inactive-days':'new-days']*86400) return 0;
    // Count registration and its first visit together. A returning reader
    // belongs solely to "Never posted", even when the account is very old.
    return $posted?1:($seen<=(int)$user['joined']+86400?3:2);
};
$preferences=static function(AddonContext $ctx) use ($prefix,$accounts,$ready,$valid): string {
    if (!$ctx->member) return '';
    $raw=setting($prefix.$ctx->member);
    $available=$ready($ctx) && ($user=$accounts([$ctx->member])[$ctx->member]??null);
    if (!$available && !$raw) return '';
    $html='<section id="member-reminders" class="card pad stack"><h2>Member reminders</h2>';
    if ($raw!=='') {
        $active=$available && $valid($user,json_decode($raw,true),seoSiteUrl());
        return $html.'<p>'.($active?'Reminder emails are on.':'Reminder emails are paused.').
            '</p>'.$ctx->button('stop','Stop reminders').'</section>';
    }
    return $html.'<p>Get an occasional email inviting you back after time away. At most once every '.
        (int)$ctx->options['cooldown'].' days. You can stop at any time.</p>'.$ctx->button('subscribe','Email me a reminder').'</section>';
};

// Scan consent records only on an unlocked administrator’s review screen.
// Limit working memory to a page of preferences and three bounded batches.
$preview=static function(AddonContext $ctx) use ($accounts,$prefix,$valid,$cohort): array {
    $batches=array_fill(1,3,['count'=>0,'recipients'=>[]]);
    $now=time();
    $base=seoSiteUrl();
    $after=$prefix;
    do {
        $rows=rows('SELECT name,value FROM settings WHERE name LIKE ? AND name>? ORDER BY name LIMIT 200',[$prefix.'%',$after]);
        $items=[];
        foreach ($rows as $row) {
            $after=$row['name'];
            $uid=(int)substr($after,strlen($prefix));
            if ($uid>0 && $after===$prefix.$uid) $items[$uid]=json_decode($row['value'],true);
        }
        if (!$items) continue;
        $users=$accounts(array_keys($items));
        foreach ($items as $uid=>$pref) {
            $user=$users[$uid]??null;
            if (!$valid($user,$pref,$base) || ($pref['pending']['at']??0)>$now-86400) continue;
            $group=$cohort($ctx->options,$user,$pref,$now);
            if ($group && ++$batches[$group]['count']<=(int)$ctx->options['batch'])
                $batches[$group]['recipients'][$uid]=$pref;
        }
    } while (count($rows)===200);
    return $batches;
};
$token=static fn(int $group,array $recipients): string=>hash_hmac('sha256',
    json_encode([$group,$recipients],JSON_THROW_ON_ERROR),$_SESSION['csrf']);

return [
    'member.settings'=>$preferences,
    'admin.dashboard'=>static function() use ($page): string {
        global $admin;
        return $admin?'<section class="card pad ax-head"><h2>Member reminders</h2><a class="btn soft" href="'.$page.'">Review invitations</a></section>':'';
    },
    'page'=>static function(AddonContext $ctx) use ($ready,$preferences,$labels,$token,$body,$subject,$preview): string {
        global $admin;
        if (!$admin) return $preferences($ctx)?:'<p class="card pad">Reminder preferences are available to eligible members with verified email updates.</p>';
        memberAdminActor();
        if (!$ready($ctx)) return '<section class="card pad"><h2>Reminders paused</h2><p>Enable email updates, set the public HTTPS address and choose Everyone or Members as the add-on audience.</p></section>';
        $html='<div class="stack ax-invitations"><section class="card pad"><h2>Email preview</h2><div class="ax-letter"><strong>'.esc($subject).'</strong><p>'.
            nl2br(esc($body(seoSiteUrl()))).'</p></div><p>Only members who requested reminders and verified email updates are counted. '.
            'Each batch expires after 24 hours.</p><details class="ax-config"><summary>Review and send a batch</summary>'.
            '<p>Queue a group below, then check the recipients with a dry run.</p><code>php console.php member-reminders</code>'.
            '<p>To deliver the reviewed batch, run this command once.</p><code>php console.php member-reminders --send</code></details></section>'.
            '<div class="ax-cohorts">';
        $days=(int)$ctx->options['new-days'];
        $help=[1=>'Posted previously, away for at least '.(int)$ctx->options['inactive-days'].' days.',
            2=>"Returned after the first day without posting, away for at least $days days.",
            3=>"No posts or visits after the first day, away for at least $days days."];
        foreach ($preview($ctx) as $group=>$batch) {
            $html.='<section class="card pad"><div class="ax-head"><h2>'.$labels[$group].'</h2><strong class="ax-total">'.$batch['count'].' eligible</strong></div><p>'.$help[$group].'</p>';
            if ($batch['count']) $html.=$ctx->formStart('queue',$group).'<input type="hidden" name="batch" value="'.
                $token($group,$batch['recipients']).'"><button class="primary">Queue reminders ('.count($batch['recipients']).')</button></form>';
            $html.='</section>';
        }
        return $html.'</div></div>';
    },
    'action.subscribe'=>static function(AddonContext $ctx,array $data) use ($ready,$prefix,$accounts,$binding): void {
        $uid=$ctx->member;
        ensure($uid && !$data['target'] && $ready($ctx) && ($user=$accounts([$uid])[$uid]??null),'Verify email updates first.',403);
        ensure(setting($prefix.$uid)==='','Check your reminder preferences.',409);
        $nonce=bin2hex(random_bytes(16));
        configure($prefix.$uid,json_encode(['version'=>(int)$user['version'],'binding'=>$binding($user,seoSiteUrl(),$nonce),
            'nonce'=>$nonce,'since'=>time(),'last'=>0],JSON_THROW_ON_ERROR));
        $_SESSION['notice']='Reminder emails enabled.';
    },
    'action.stop'=>static function(AddonContext $ctx,array $data) use ($prefix): void {
        ensure($ctx->member && !$data['target'],'Account required.',403);
        query('DELETE FROM settings WHERE name=?',[$prefix.$ctx->member]);
        $_SESSION['notice']='Reminder emails stopped.';
    },
    'action.queue'=>static function(AddonContext $ctx,array $data) use ($ready,$prefix,$preview,$labels,$token): void {
        $actor=memberAdminActor();
        $group=$data['target'];
        ensure(isset($labels[$group]) && ($revision=$ready($ctx)),'Reminders unavailable.',403);
        $recipients=$preview($ctx)[$group]['recipients'];
        ensure($recipients && hash_equals($token($group,$recipients),field('batch',64)),'Members changed. Review the new preview.',409);
        foreach ($recipients as $uid=>$pref) {
            $pref['pending']=['at'=>time(),'group'=>$group,'revision'=>$revision];
            configure($prefix.$uid,json_encode($pref,JSON_THROW_ON_ERROR));
        }
        audit($actor,'Queued '.count($recipients).' reminders · '.$labels[$group]);
        $_SESSION['notice']='Reminders queued for the delivery command.';
    },
    'dispatch'=>static function(AddonContext $ctx,array $data) use ($ready,$prefix,$accounts,$valid,$cohort,$subject,$body): string {
        ensure(PHP_SAPI==='cli','Command line only.',403);
        $send=($data['send']??false)===true;
        if (!$ready($ctx)) return 'Reminders paused.';
        $deliver=$data['deliver']??null;
        if ($send && !$deliver) siteSender();
        $report=['ready'=>0,'skipped'=>0,'sent'=>0,'failed'=>0];
        $queue=rows('SELECT name,value FROM settings WHERE name LIKE ? AND value LIKE ? ORDER BY name LIMIT '.
            (int)$ctx->options['batch'],[$prefix.'%','%"pending":%']);
        foreach ($queue as $row) {
            $key=$row['name'];
            $uid=(int)substr($key,strlen($prefix));
            if ($uid<=0 || $key!==$prefix.$uid) continue;
            $claim=static function() use ($ctx,$ready,$accounts,$valid,$cohort,$send,$key,$uid,$row): ?array {
                if (!($revision=$ready($ctx)) || setting($key)!==$row['value']) return null;
                $pref=json_decode($row['value'],true);
                $pending=$pref['pending']??null;
                if (!is_array($pending)) return null;
                $now=time();
                $base=seoSiteUrl();
                $user=$accounts([$uid])[$uid]??null;
                $ok=$valid($user,$pref,$base) && ($pending['revision']??null)===$revision &&
                    ($pending['at']??0)>$now-86400 && $pending['at']<=$now &&
                    ($pending['group']??0)>0 && $cohort($ctx->options,$user,$pref,$now)===$pending['group'];
                // Consume before delivery. Overlapping workers and ambiguous
                // transport failures cannot retry the same invitation.
                if ($send) {
                    unset($pref['pending']);
                    if ($ok) $pref['last']=$now;
                    configure($key,json_encode($pref,JSON_THROW_ON_ERROR));
                }
                return $ok?[$user['email'],$base]:null;
            };
            $letter=$send?atomic($claim):$claim();
            if (!$letter) {++$report['skipped'];continue;}
            ++$report['ready'];
            if (!$send) continue;
            try {
                $ok=($deliver??deliverCommunityEmail(...))($letter[0],$subject,$body($letter[1]));
                ++$report[$ok?'sent':'failed'];
            } catch (Throwable) {++$report['failed'];}
        }
        return json_encode($report,JSON_THROW_ON_ERROR);
    }
];
