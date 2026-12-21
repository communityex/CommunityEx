<?php
declare(strict_types=1);
require_once __DIR__.'/GroupQuotas.php';

const GROUP_LIMIT_FIELDS=[
    'upload_mib'=>'Uploads in MiB','downloads'=>'Distinct download listings',
    'topics'=>'New topics','posts'=>'Total posts','conversations'=>'New conversations',
    'messages'=>'Private messages','reports'=>'Reports'
];

// SQLite MIN ignores NULL. Every membership participates, including a
// secondary group. A blank limit inherits and an explicit zero blocks.
function memberGroupLimits(int $uid): array {
    $limits=one('SELECT MIN(g.upload_mib) upload_mib, MIN(g.downloads) downloads,
        MIN(g.topics) topics, MIN(g.posts) posts, MIN(g.conversations) conversations,
        MIN(g.messages) messages, MIN(g.reports) reports FROM membership m
        JOIN group_limits g ON m.team=g.team WHERE m.user=?',[$uid]);
    foreach ($limits as $value) ensure($value===null || (is_int($value) && $value>=0),
        'A group limit needs administrator review.',503);
    return $limits;
}

function groupDailyLimit(int $site,?int $group): ?int {
    // Existing site policies use zero for unlimited. Group forms instead
    // distinguish inheritance (blank) from an intentional block (zero).
    if (!$site) return $group;
    return $group===null?$site:min($group,$site);
}

// Called after the ordinary file ACL, file integrity and range checks,
// immediately before a GET response streams its first byte. A failed or
// interrupted transfer can be retried without taking a second slot.
function reserveGroupDownload(array $file,?int $bytes=null): void {
    global $me;
    $uid=$me['id']??0;
    if (!$uid || !$file['download'] || ($_SERVER['REQUEST_METHOD']??'')!=='GET') return;
    try {
        if (!value('SELECT 1 FROM membership WHERE user=? LIMIT 1',[$uid])) return;
        atomic(static function() use($file,$uid,$me,$bytes) {
            ensure(value('SELECT 1 FROM users WHERE id=? AND version=? AND blocked=0',[$uid,$me['version']]),
                'Sign in again before downloading.',403);
            $listing=$file['download'];
            // Screenshots share the listing ID. Count packages only.
            if (!value("SELECT 1 FROM files f LEFT JOIN media m ON m.file=f.id WHERE f.id=? AND f.download=?
                AND (m.root='downloads' OR (m.file IS NULL AND f.digest IS NOT NULL))",[$file['id'],$listing])) return;
            reserveListingUsage($uid,$listing,$bytes??$file['bytes']);
        });
    } catch (Throwable $error) {
        // downloadRange has already described a binary response. A denial
        // must reach the normal HTML error handler with its own length.
        if (PHP_SAPI!=='cli' && !headers_sent()) {
            foreach (['Accept-Ranges','Content-Length','Content-Range','Content-Disposition'] as $name) header_remove($name);
            header('Content-Type: text/html; charset=utf-8');
        }
        throw $error;
    }
}

// Both delivery paths call this inside the transaction that authorized the
// package. A redirect without a declared size cannot satisfy a byte cap.
function reserveListingUsage(int $uid,int $listing,?int $bytes): void {
    $limit=memberGroupLimits($uid)['downloads'];
    $rules=groupQuotasFor($uid);
    if ($limit===null && !$rules) return;
    if ($minimum=$rules['download_min_posts']??0) {
        ensure(value('SELECT count(*) FROM posts p JOIN topics t ON t.id=p.topic
            WHERE p.author=? AND p.hidden=0 AND t.hidden=0',[$uid])>=$minimum,
            "You need $minimum published posts before downloading.",403);
    }
    $starts=quotaPeriodStarts(time());
    reserveListingSlots($uid,$listing,$limit,$rules,$starts);
    if (isset($rules['download_day_kib']) || isset($rules['download_week_kib']) || isset($rules['download_month_kib'])) {
        ensure($bytes!==null,'An administrator must specify the external file size before your group can download it.',403);
        reserveTransferBytes($uid,$bytes,$rules,$starts);
    }
}

// Additional per-group settings use the same transaction and revision as the
// daily limits. Existing installations need no schema change or data conversion.
const POST_ATTACHMENT_FIELDS=[
    'attachment_count'=>['Files per post',20,'5'],
    'attachment_mib'=>['MiB per file',5,'5'],
    'attachment_storage_mib'=>['Stored forum attachments per member in MiB',1000000,'No group cap']
];

function decodePostLimits(string $raw): array {
    $values=json_decode($raw,true,4);
    ensure(is_array($values) && !array_diff_key($values,POST_ATTACHMENT_FIELDS),'Invalid group attachment policy.',503);
    foreach ($values as $key=>$value) {
        ensure(is_int($value) && $value>=0 && $value<=POST_ATTACHMENT_FIELDS[$key][1],
            'Review the group attachment limits.',503);
    }
    return $values;
}

function savePostLimits(int $team): void {
    // Older admin forms cannot reset a newer policy by omitting its inputs.
    if (!array_intersect_key($_POST,POST_ATTACHMENT_FIELDS)) return;
    $policy=[];
    foreach (POST_ATTACHMENT_FIELDS as $key=>[$label,$max]) {
        ensure(array_key_exists($key,$_POST),'Incomplete attachment limits. Reload the form.');
        $v=field($key,7,false);
        if ($v==='') continue;
        ensure(preg_match('/^(0|[1-9][0-9]{0,6})$/D',$v) && (int)$v<=$max,
            "Use a whole number from 0 to $max for $label or leave it blank.");
        $policy[$key]=(int)$v;
    }
    $setting='group_attachment_'.$team;
    if ($policy) configure($setting,json_encode($policy,JSON_THROW_ON_ERROR));
    else query('DELETE FROM settings WHERE name=?',[$setting]);
}

function groupPostLimitsForm(int $team): void {
    $values=decodePostLimits(setting('group_attachment_'.$team,'{}'));
    echo '<fieldset class="stack"><legend>Forum attachments</legend>'.
        '<p>New topics and replies share these limits. A blank field inherits. Zero disables attachments. The smallest explicit limit across all groups wins.</p>';
    foreach (POST_ATTACHMENT_FIELDS as $key=>[$label,$max,$placeholder]) {
        echo '<label>'.esc($label).'<input name="'.$key.'" type="number" inputmode="numeric" min="0" max="'.$max.
            '" step="1" placeholder="Inherit · '.esc($placeholder).'" value="'.esc($values[$key]??'').'"></label>';
    }
    $budget=postRequestBudget();
    $request=$budget===PHP_INT_MAX?'PHP has no configured POST size limit.':'PHP currently leaves about '.postUploadSize($budget).' for attachments per request.';
    echo '<small>Defaults are 5 files of 5 MiB each. '.esc($request).' The post editor can send smaller parts where supported. The completed files still count against all group limits. Web server limits can be smaller. Stored space includes held posts and voice notes and does not reset daily.</small></fieldset>';
}

// The per-request budget is a constraint of this PHP host. Keep it separate
// from saved group policy so a migration to a larger host preserves settings.
function postRequestBudget(?int $postMax=null): int {
    $postMax??=ini_parse_quantity((string)ini_get('post_max_size'));
    return $postMax>0?max(0,$postMax-min(1048576,intdiv($postMax,8))):PHP_INT_MAX;
}

function postUploadLimits(int $uid,bool $split=false): array {
    return postUploadPolicies($uid)[(int)$split];
}

// Both picker modes share one live member quota snapshot. A submission
// calls postUploadLimits again and accounts for usage inside the writer lock.
function postUploadPolicies(int $uid): array {
    $rules=groupQuotasFor($uid);
    if ($uid>0) {
        $keys=array_map(static fn($id)=>'group_attachment_'.$id,array_column(rows(
            'SELECT g.team FROM membership m JOIN group_limits g ON g.team=m.team WHERE m.user=?',[$uid]),'team'));
        foreach (array_chunk($keys,200) as $batch) {
            $marks=implode(',',array_fill(0,count($batch),'?'));
            foreach (rows("SELECT value FROM settings WHERE name IN ($marks)",$batch) as $row) {
                foreach (decodePostLimits($row['value']) as $field=>$number) {
                    $rules[$field]=min($rules[$field]??PHP_INT_MAX,$number);
                }
            }
        }
    }
    $bytes=($rules['attachment_mib']??5)*1048576;
    if (isset($rules['attachment_kib'])) $bytes=min($bytes,$rules['attachment_kib']*1024);
    $phpFile=ini_parse_quantity((string)ini_get('upload_max_filesize'));
    $retained=$daily=null;
    $capacity=PHP_INT_MAX;
    if (isset($rules['attachment_storage_mib'])) $capacity=$rules['attachment_storage_mib']*1048576;
    if (isset($rules['attachment_storage_kib'])) $capacity=min($capacity,$rules['attachment_storage_kib']*1024);
    if ($capacity!==PHP_INT_MAX) {
        $used=(int)value('SELECT COALESCE(SUM(f.bytes),0) FROM files f JOIN posts p ON p.id=f.post WHERE p.author=?',[$uid]);
        if (setting('chat_audio_schema')==='1') $used+=(int)value(
            'SELECT COALESCE(SUM(a.bytes),0) FROM chat_audio a JOIN chat_messages m ON m.id=a.message_id WHERE m.author=?',[$uid]);
        $retained=max(0,$capacity-$used);
    }
    if ($uid>0) {
        // The editor only needs the daily ceiling. Avoid summing every
        // stored voice note here. Saving still checks total site usage.
        $budget=value('SELECT daily_mib FROM storage_budget WHERE id=1');
        ensure($budget!==false,'Storage accounting is unavailable. Contact an administrator.',503);
        $limit=groupDailyLimit((int)$budget,memberGroupLimits($uid)['upload_mib']);
        if ($limit!==null) {
            $used=(int)value('SELECT bytes FROM member_upload_usage WHERE member=? AND day=?',[$uid,intdiv(time(),86400)]);
            $daily=max(0,$limit*1048576-$used);
            if (!$limit) $rules['attachment_count']=0;
        }
    }
    $sizes=[$phpFile>0?min($bytes,$phpFile):$bytes,$bytes];
    $modes=[];
    foreach ($sizes as $split=>$bytes) {
        $count=min($rules['attachment_count']??5,$split?20:max(0,(int)ini_get('max_file_uploads')));
        $total=$split?$count*$bytes:postRequestBudget();
        if (isset($rules['attachment_total_kib'])) $total=min($total,$rules['attachment_total_kib']*1024);
        if (!$capacity || !$bytes || !$total || !ini_get('file_uploads')) $count=0;
        $modes[]=compact('count','bytes','total','retained','daily');
    }
    return $modes;
}

function postUploadSize(int $bytes): string {
    if ($bytes<1024) return $bytes.' B';
    if ($bytes<1048576) return intdiv($bytes,1024).' KiB';
    return rtrim(rtrim(number_format(floor($bytes/10485.76)/100,2,'.',''),'0'),'.').' MiB';
}

function saveGroupLimits(int $id,int $uid): string {
    global $admin,$db,$me;
    ensure($admin && ($me['id']??null)===$uid && $db->inTransaction() &&
        value("SELECT 1 FROM users WHERE id=? AND version=? AND role='admin' AND blocked=0",[$uid,$me['version']]),
        'Administrator access required.',403);
    ensure($id>0 && (string)$id===field('id',18) && value('SELECT 1 FROM teams WHERE id=?',[$id]),'Group not found.',404);
    $revision=(int)value('SELECT revision FROM group_limits WHERE team=?',[$id]);
    ensure(field('group_revision',18)===(string)$revision,'Group limits changed. Reload before saving.',409);
    $fields=['team'=>$id,'revision'=>$revision+1];
    foreach (GROUP_LIMIT_FIELDS as $key=>$label) {
        ensure(array_key_exists($key,$_POST),'Incomplete group limits. Reload before saving.');
        $raw=field($key,7,false);
        $max=$key==='upload_mib'?1000000:10000;
        ensure($raw==='' || (preg_match('/^(0|[1-9][0-9]{0,6})$/D',$raw) && (int)$raw<=$max),
            "Use a whole number from 0 to $max or leave $label blank.");
        $fields[$key]=$raw===''?null:(int)$raw;
    }
    if ($revision) {
        query('UPDATE group_limits SET revision=?,upload_mib=?,downloads=?,topics=?,posts=?,conversations=?,messages=?,reports=?
            WHERE team=?',[$fields['revision'],$fields['upload_mib'],$fields['downloads'],$fields['topics'],$fields['posts'],
                $fields['conversations'],$fields['messages'],$fields['reports'],$id]);
    } else add('group_limits',$fields);
    savePostLimits($id);
    saveGroupQuotas($id);
    audit($uid,"Changed usage and attachment limits for group #$id");
    $_SESSION['notice']='Group limits saved.';
    return '?p=group-limits&id='.$id;
}

function groupLimitsPage(): void {
    global $admin;
    ensure($admin,'Administrator access required.',403);
    titleBar('Group limits','<a class="btn soft" href="?p=admin-members">Members</a>');
    $groups=[];
    foreach (rows('SELECT id,name FROM teams ORDER BY name COLLATE NOCASE,id') as $g)
        $groups[$g['id']]=$g['name'].' (#'.$g['id'].')';
    if (!$groups) {echo '<p class="empty">Create or import a member group to set limits.</p>';return;}
    $id=(int)param('id',(string)array_key_first($groups));
    ensure(isset($groups[$id]),'Group not found.',404);
    $row=one('SELECT * FROM group_limits WHERE team=?',[$id]);
    require_once __DIR__.'/GroupLimitImport.php';
    $review=GroupLimitImport::reviewForTeam($id);
    echo '<div class="stack"><form class="tools" method="get"><input type="hidden" name="p" value="group-limits">'.
        '<label>Member group<select name="id">'.options($groups,$id).'</select></label><button class="soft">View group</button></form>';
    echo '<section class="card pad"><h2>'.esc($groups[$id]).'</h2>';
    if ($review) {
        echo '<div class="notice"><strong>Import notes</strong><p>Check these source rules against the current settings.</p><ul>';
        foreach ($review as $note) echo '<li>'.esc($note).'</li>';
        echo '</ul></div>';
    }
    echo '<p>Daily allowances are per account and reset at midnight UTC. Leave a field blank to inherit. Enter 0 to block that activity. The strictest group or site limit applies.</p>'.
        '<p>Repeat requests for a download listing share one slot. Guest access follows the catalog audience. Publishing limits exempt moderators and administrators.</p>'.
        form('group-limits-save',$id).'<input type="hidden" name="group_revision" value="'.($row['revision']??0).'">';
    foreach (GROUP_LIMIT_FIELDS as $key=>$label) {
        echo '<label>'.$label.' per day<input name="'.$key.'" type="number" inputmode="numeric" min="0" max="'.
            ($key==='upload_mib'?1000000:10000).'" step="1" placeholder="Inherit" value="'.esc($row[$key]??'').'"></label>';
    }
    groupPostLimitsForm($id);
    groupQuotasForm($id);
    echo '<button class="primary">Save group limits</button></form></section>'.ApprovalPolicy::controls('group',$id).'</div>';
}
