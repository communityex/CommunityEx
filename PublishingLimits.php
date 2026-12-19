<?php
declare(strict_types=1);
require_once __DIR__.'/GroupLimits.php';

// Label, first seven days, established account. A new topic includes its
// first post and a new conversation includes its first private message.
const PUBLISHING_LIMITS=[
    'topics'=>['New topics',4,20],
    'posts'=>['Total forum posts',20,120],
    'conversations'=>['New conversations',3,20],
    'messages'=>['Total private messages',10,60],
    'reports'=>['Post reports',5,20],
];

function publishingLimitValue(string $kind,bool $new): int {
    $default=PUBLISHING_LIMITS[$kind][$new?1:2];
    $raw=setting(($new?'daily_new_':'daily_').$kind,(string)$default);
    // A damaged setting must not accidentally turn a limit off.
    return preg_match('/^(?:0|[1-9][0-9]{0,3}|10000)$/D',$raw)?(int)$raw:$default;
}

function publishingLimitFields(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    echo '<h2>Daily publishing limits</h2>'.
        '<input type="hidden" name="publishing_limits" value="1">'.
        '<small>Per member, resetting at midnight UTC. Enter 0 to turn off one limit. Administrators and moderators are exempt.</small>'.
        '<small>A new topic counts as a post. Starting a conversation counts as a private message. These limits work independently of the spam filter.</small>';
    foreach ([true,false] as $new) {
        echo '<fieldset class="stack"><legend>'.($new?'First 7 days':'Established accounts').'</legend>';
        foreach (PUBLISHING_LIMITS as $kind=>[$label]) {
            $key=($new?'daily_new_':'daily_').$kind;
            echo '<label>'.$label.'<input type="number" name="'.$key.'" value="'.publishingLimitValue($kind,$new).
                '" min="0" max="10000" step="1" inputmode="numeric" required></label>';
        }
        if ($new) echo box('daily_new_pm_off','Prevent new members from sending private messages, including replies',setting('daily_new_pm_off')==='1');
        echo '</fieldset>';
    }
}

function savePublishingLimits(): void {
    global $db,$admin;
    ensure($admin,'Administrator access required.',403);
    // Older guard forms have none of these controls. Never reset settings
    // because an old page was submitted during an upgrade.
    if (!array_key_exists('publishing_limits',$_POST) && !array_filter(array_keys($_POST),
        static fn($name)=>str_starts_with((string)$name,'daily_'))) return;
    ensure($db->inTransaction(),'Save publishing limits in the settings transaction.',500);
    ensure(($_POST['publishing_limits']??null)==='1','Reload the publishing limits form.');
    $settings=[];
    foreach (['daily_new_','daily_'] as $prefix) {
        foreach (PUBLISHING_LIMITS as $kind=>[$label]) {
            $key=$prefix.$kind;
            $number=field($key,5);
            ensure(preg_match('/^(?:0|[1-9][0-9]{0,3}|10000)$/D',$number),
                'Choose a whole number from 0 to 10,000 for '.strtolower($label).'.');
            $settings[$key]=$number;
        }
    }
    $off=$_POST['daily_new_pm_off']??'0';
    ensure(in_array($off,['0','1','on'],true),'Invalid new member messaging option.');
    $settings['daily_new_pm_off']=$off==='0'?'0':'1';
    foreach ($settings as $key=>$number) configure($key,$number);
}

function enforcePublishingLimits(string $action,int $target): void {
    $kinds=match($action) {
        'create'=>['topics','posts'],
        'reply'=>['posts'],
        'send'=>$target===0?['conversations','messages']:['messages'],
        'report'=>['reports'],
        default=>[]
    };
    if (!$kinds) return;
    enforcePublishingKinds($kinds,$action==='send');
}

// Private chat opens a room before the first message is sent. Share the
// daily counters with the inbox while charging each operation exactly once.
function enforcePublishingKinds(array $kinds,bool $private): void {
    global $db,$me;
    ensure($db->inTransaction(),'Check publishing limits in the write transaction.',500);
    $uid=member();
    if (in_array($me['role'],['admin','moderator'],true)) return;
    $now=time();
    $new=$me['joined']>$now-7*86400;
    if ($new && $private) {
        ensure(setting('daily_new_pm_off')!=='1','Private messaging is unavailable during the first seven days.',403);
    }
    $midnight=(intdiv($now,86400)+1)*86400;
    $groups=memberGroupLimits($uid);
    foreach ($kinds as $kind) {
        $limit=groupDailyLimit(publishingLimitValue($kind,$new),$groups[$kind]);
        if ($limit===null) continue;
        ensure($limit>0,'Your group does not permit '.strtolower(PUBLISHING_LIMITS[$kind][0]).'.',403);
        // Sessions and devices share one counter. The outer transaction rolls
        // back every increment if a second limit or the actual write fails.
        $key=hash('sha256','daily-publish:'.$uid.':'.$kind);
        $hits=isMysql($db)?MysqlWrites::countLimit($key,$now,$midnight,true)['hits']:
            query('INSERT INTO limits(bucket,hits,expires) VALUES(?,1,?)
                ON CONFLICT(bucket) DO UPDATE SET hits=CASE WHEN expires<=? THEN 1 ELSE hits+1 END,
                expires=excluded.expires RETURNING hits',[$key,$midnight,$now])->fetchColumn();
        ensure($hits<=$limit,'Daily limit reached for '.strtolower(PUBLISHING_LIMITS[$kind][0]).'. Try again after midnight UTC.',429);
    }
}
